<?php

namespace App\Filament\Widgets\Bowl;

use App\Support\BowlStatus;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

/** Whether people keep picking after the first few games. */
class BowlPicksByDay extends BaseWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 1;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Picks by game day')
            ->records(fn (): array => BowlStatus::picksByGameDay())
            ->columns([
                TextColumn::make('day')->label('Day')->weight('medium'),
                TextColumn::make('games')->label('Games')->alignEnd(),
                TextColumn::make('people')->label('People')->alignEnd(),
                TextColumn::make('picks')->label('Picks')->alignEnd(),
            ])
            ->emptyStateHeading('No games yet')
            ->paginated(false);
    }
}
