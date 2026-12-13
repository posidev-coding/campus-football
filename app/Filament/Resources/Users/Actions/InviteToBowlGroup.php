<?php

namespace App\Filament\Resources\Users\Actions;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\MemberMessages;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;

/**
 * Tick people on the Users list and invite them into a private Bowl Group:
 * pickem:group-invite without anybody typing an address.
 *
 * It RUNS that command, by account id, rather than sending anything itself,
 * so the ledger, the mail budget and the refusals are the command's own and a
 * person invited both ways is still mailed once. The modal is its --dry run.
 *
 * Only groups the signed-in admin started: the invite says it is from the
 * group's owner, and nobody sends one in somebody else's name from here.
 */
class InviteToBowlGroup
{
    public const NAME = 'inviteToBowlGroup';

    public static function make(): BulkAction
    {
        return BulkAction::make(self::NAME)
            ->label('Invite to my Bowl Group')
            ->icon(Heroicon::OutlinedEnvelope)
            ->visible(fn (): bool => self::groups()->isNotEmpty())
            ->modalHeading('Invite to my Bowl Group')
            ->modalDescription('A personal invite, from you. Nobody on this list gets the general announcement after it.')
            ->modalSubmitActionLabel('Send the invites')
            ->schema(fn (Collection $records): array => [
                Select::make('group')
                    ->label('Group')
                    ->options(self::groups()->pluck('name', 'id')->all())
                    ->default(self::groups()->keys()->first())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                View::make('filament.users.bowl-invite-plan')
                    ->viewData(fn (Get $get): array => self::modal($records, self::groups()->get((int) $get('group')))),
            ])
            ->action(fn (Collection $records, array $data) => self::send($records, self::groups()->get((int) $data['group'])))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * What each person would hear, decided the way the command decides it.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, array{user: User, sends: bool, mail: bool, note: string}>
     */
    public static function plan(Collection $people, Group $group): Collection
    {
        $members = $group->members()->pluck('users.id');
        $sent = MemberMessages::sent(MemberMessages::key(MemberMessages::BOWL_GROUP_INVITE), $people->pluck('id')->all());

        return $people->sortBy(fn (User $user): string => $user->name)->values()->map(function (User $user) use ($members, $sent): array {
            $refusal = MemberMessages::mailRefusal($user);

            [$sends, $note] = match (true) {
                $members->contains($user->getKey()) => [false, 'Skipped: already in the group'],
                $sent->has($user->getKey()) => [false, 'Skipped: already invited'],
                $refusal !== null => [true, "In the app only: {$refusal}"],
                default => [true, 'Email'],
            };

            return ['user' => $user, 'sends' => $sends, 'mail' => $sends && $refusal === null, 'note' => $note];
        });
    }

    /**
     * @param  Collection<int, User>  $people
     * @return array{plan: Collection<int, array{user: User, sends: bool, mail: bool, note: string}>, link: ?string}
     */
    private static function modal(Collection $people, ?Group $group): array
    {
        return [
            'plan' => $group === null ? collect() : self::plan($people, $group),
            'link' => $group === null ? null : route('bowl.group', ['code' => $group->code]),
        ];
    }

    /**
     * The Bowl Groups the signed-in admin started, by id.
     *
     * @return Collection<int, Group>
     */
    private static function groups(): Collection
    {
        return Group::query()
            ->bowlGroups()
            ->whereHas('members', fn (Builder $member) => $member
                ->whereKey(auth()->id())
                ->where('group_members.role', GroupMember::COMMISSIONER))
            ->latest('id')
            ->get()
            ->keyBy('id');
    }

    /** @param  Collection<int, User>  $people */
    private static function send(Collection $people, ?Group $group): void
    {
        $sending = $group === null ? collect() : self::plan($people, $group)->where('sends', true);

        if ($sending->isEmpty()) {
            Notification::make()->warning()->title('Nobody new to invite')->send();

            return;
        }

        $failed = Artisan::call('pickem:group-invite', [
            'code' => $group->code,
            '--to' => $sending->map(fn (array $row): int => $row['user']->getKey())->implode(','),
        ]) !== 0;

        if ($failed) {
            Notification::make()->danger()->persistent()->title('Nothing sent')->body(e(trim(Artisan::output())))->send();

            return;
        }

        $mails = $sending->where('mail', true)->count();

        Notification::make()->success()
            ->title('Invited '.$sending->count().' to '.e($group->name))
            ->body("{$mails} by email, ".($sending->count() - $mails).' in the app only.')
            ->send();
    }
}
