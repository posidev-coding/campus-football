<?php

namespace App\Filament\Resources\Groups\RelationManagers;

use App\Actions\JoinBowl;
use App\Actions\RemoveGroupMember;
use App\Exceptions\BowlNotOpen;
use App\Exceptions\NotGroupCommissioner;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Search;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is in this group, and the two writes this surface has.
 *
 * Adding is for a private BOWL GROUP only, and rides `JoinBowl`, the door its
 * link goes through. A weekly group and a room are joined by the person
 * themselves: JoinGroup charges wallets, grants XP and fills rooms.
 *
 * Removing rides `RemoveGroupMember`, which owns the rule that only a
 * commissioner may show somebody the door and that the commissioner cannot
 * remove themselves (that is LeaveGroup's, which knows a group must not lose
 * its runner). Its refusal is surfaced as a failure notification rather than
 * swallowed — an admin pressing Remove and seeing nothing happen would
 * reasonably press it again.
 */
class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    protected static ?string $title = 'Members';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('avatar')
                    ->label('')
                    ->circular()
                    ->state(fn (User $record): ?string => $record->avatarUrl()),
                TextColumn::make('name')
                    ->state(fn (User $record): string => $record->name)
                    ->weight('medium'),
                TextColumn::make('handle')->fontFamily('mono')->size('xs')->placeholder('—'),
                TextColumn::make('role')
                    ->badge()
                    ->state(fn (User $record): string => $record->pivot->role === GroupMember::COMMISSIONER
                        ? 'Commissioner'
                        : 'Member')
                    ->color(fn (User $record): string => $record->pivot->role === GroupMember::COMMISSIONER
                        ? 'warning'
                        : 'gray'),
                TextColumn::make('joined')
                    ->label('Joined')
                    ->state(fn (User $record) => $record->pivot->created_at)
                    ->since()
                    ->color('gray'),
            ])
            ->emptyStateHeading('Nobody has joined yet')
            ->headerActions([$this->add()])
            ->recordActions([$this->remove()])
            ->toolbarActions([]);
    }

    private function add(): Action
    {
        return Action::make('add')
            ->label('Add people')
            ->icon(Heroicon::OutlinedUserPlus)
            ->visible(fn (): bool => $this->group()->isBowl() && ! $this->group()->isBowlHouse())
            ->modalHeading(fn (): string => 'Add people to '.$this->group()->name)
            ->modalDescription('They go in the '.Bowl::CHALLENGE.' too, with the same picks. Nobody is told they were added.')
            ->modalSubmitActionLabel('Add them')
            ->schema([
                Select::make('people')
                    ->label('Who')
                    ->placeholder('Name, handle or email')
                    ->searchPrompt('Type a name, handle or email')
                    ->helperText('Anybody with an account who is not in the group. An unconfirmed email has '.Bowl::CONFIRMATION_DAYS.' days from joining the Challenge before those picks stop counting.')
                    ->multiple()
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->addable()
                        ->tap(fn (Builder $query) => Search::everyTerm(
                            $query,
                            ['users.first_name', 'users.last_name', 'users.handle', 'users.email'],
                            $search,
                            prefix: false,
                        ))
                        ->orderBy('last_name')
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(fn (User $user): array => [$user->id => self::label($user)])
                        ->all())
                    ->getOptionLabelsUsing(fn (array $values): array => $this->addable()
                        ->whereKey($values)
                        ->get()
                        ->mapWithKeys(fn (User $user): array => [$user->id => self::label($user)])
                        ->all()),
            ])
            ->action(function (array $data): void {
                $people = $this->addable()->whereKey($data['people'])->get();

                try {
                    // All of them or none: a refusal halfway would leave the
                    // admin working out who made it.
                    DB::transaction(fn () => $people->each(
                        fn (User $user) => app(JoinBowl::class)->handle($user, $this->group()),
                    ));
                } catch (BowlNotOpen) {
                    Notification::make()->danger()
                        ->title('Nobody was added')
                        ->body("Bowl Pick'em is not open, so nobody can join it yet.")
                        ->send();

                    return;
                }

                // The group's standings are held for 30 seconds, and they list
                // the people who have not picked.
                BowlBoard::forget(Bowl::houseSlate(), $this->group());

                Notification::make()->success()
                    ->title('Added '.$people->count().' to '.e($this->group()->name))
                    ->send();
            });
    }

    private function group(): Group
    {
        /** @var Group */
        return $this->getOwnerRecord();
    }

    /**
     * Every account without a seat in this group.
     *
     * @return Builder<User>
     */
    private function addable(): Builder
    {
        return User::query()->whereNotIn('users.id', $this->group()->memberships()->select('user_id'));
    }

    /** The address is here because two people can share a name. */
    private static function label(User $user): string
    {
        return "{$user->name} ({$user->email})".($user->hasVerifiedEmail() ? '' : ', unconfirmed');
    }

    private function remove(): Action
    {
        return Action::make('remove')
            ->label('Remove')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Their picks and results stay on the record — removal ends the membership, it does not rewrite the season.')
            ->action(function (User $record): void {
                try {
                    // Through the Action, always: it is where "only a
                    // commissioner may do this" actually lives.
                    app(RemoveGroupMember::class)->handle(
                        auth()->user(),
                        $this->getOwnerRecord(),
                        $record,
                    );
                } catch (NotGroupCommissioner) {
                    // The admin does not run this group. Say so rather than
                    // failing quietly, which reads as a broken button.
                    Notification::make()->danger()
                        ->title('Only a commissioner of this group can remove somebody')
                        ->body('Removal is the commissioner\'s call, not the panel\'s.')
                        ->send();

                    return;
                }

                Notification::make()->success()->title('Removed')->send();
            });
    }
}
