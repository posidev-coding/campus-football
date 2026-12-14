<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\Bowl\BowlGroups;
use App\Filament\Widgets\Bowl\BowlJoins;
use App\Filament\Widgets\Bowl\BowlPicksByDay;
use App\Filament\Widgets\Bowl\BowlTotals;
use App\Models\User;
use App\Support\BowlStatus;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Bowl Pick'em: who joined, confirmed and picked, and who to nudge.
 *
 * Every account is on the list, the ones who never joined included, and the
 * people worth a text come first. Read on a phone, so a row is a name, where
 * they stand and a count; a tap opens the person on Users, where the phone
 * number is. Nothing here sends or changes anything.
 *
 * The answers are App\Support\BowlStatus's.
 */
class BowlPickem extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * In the URL so a total can open the list on the people it counted.
     *
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|UnitEnum|null $navigationGroup = 'Community';

    protected static ?int $navigationSort = 0;

    protected static ?string $navigationLabel = "Bowl Pick'em";

    protected static ?string $title = "Bowl Pick'em";

    protected static ?string $slug = 'bowl-pickem';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** @return list<class-string> */
    protected function getHeaderWidgets(): array
    {
        return [BowlTotals::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /** @return list<class-string> */
    protected function getFooterWidgets(): array
    {
        return [BowlGroups::class, BowlJoins::class, BowlPicksByDay::class];
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2, '2xl' => 3];
    }

    public function table(Table $table): Table
    {
        $games = BowlStatus::gameCount();

        return $table
            ->heading('Everybody')
            ->description("{$games} games to pick. People to nudge come first; tap a name to open their account.")
            ->query(fn (): Builder => BowlStatus::people())
            ->columns([
                TextColumn::make('name')
                    ->state(fn (User $record): string => $record->name)
                    ->description(fn (User $record): string => self::history($record))
                    ->weight('medium')
                    ->wrap()
                    // Without a floor the status beside it squeezes a name onto two lines.
                    ->extraCellAttributes(['style' => 'min-width: 9rem'])
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where(fn (Builder $query): Builder => $query
                            ->where('users.first_name', 'like', "%{$search}%")
                            ->orWhere('users.last_name', 'like', "%{$search}%")
                            ->orWhere('users.email', 'like', "%{$search}%"))),
                TextColumn::make('standing')
                    ->label('Status')
                    ->badge()
                    ->state(fn (User $record): string => self::standing($record)[0])
                    ->color(fn (User $record): string => self::standing($record)[1])
                    ->description(fn (User $record): ?string => self::email($record))
                    ->wrap(),
                TextColumn::make('picks_made')
                    ->label('Picks')
                    ->alignEnd()
                    ->sortable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => BowlStatus::nudgeFirst($query))
            ->filters([
                SelectFilter::make('show')
                    ->label('Show')
                    ->placeholder('Everybody')
                    ->options([
                        BowlStatus::NOT_JOINED => 'Not joined',
                        BowlStatus::NO_PICKS => 'Joined, no picks',
                        BowlStatus::PICKING => 'Picking',
                        BowlStatus::UNCONFIRMED => 'Email not confirmed',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => BowlStatus::narrow($query, $data['value'] ?? null)),
            ])
            ->deferFilters(false)
            ->recordUrl(fn (User $record): string => UserResource::getUrl('view', ['record' => $record]))
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('Nobody here');
    }

    /** @return array{0: string, 1: string} the words and their color */
    private static function standing(User $person): array
    {
        return match (true) {
            $person->joined_at === null => ['Not joined', 'gray'],
            $person->picks_made === 0 => ['No picks yet', 'warning'],
            default => ['Picking', 'success'],
        };
    }

    private static function history(User $person): string
    {
        return match (true) {
            $person->joined_at !== null => 'Joined '.BowlStatus::shortDay($person->joined_at),
            $person->invited_at !== null => 'Invited '.BowlStatus::shortDay($person->invited_at),
            default => 'Not invited',
        };
    }

    /** The unconfirmed-email warning, for somebody who joined; the rest have nothing riding on it. */
    private static function email(User $person): ?string
    {
        if ($person->joined_at === null || $person->hasVerifiedEmail()) {
            return null;
        }

        $deadline = BowlStatus::deadline($person);

        return $deadline === null
            ? 'Email not confirmed, off the standings'
            : "Must confirm email by {$deadline}";
    }

    /** This page, narrowed to one answer. */
    public static function showing(string $answer): string
    {
        return self::getUrl(['filters' => ['show' => ['value' => $answer]]]);
    }
}
