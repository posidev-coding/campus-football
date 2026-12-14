<?php

namespace App\Filament\Widgets\Bowl;

use App\Support\BowlStatus;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

/** Who joined when, and how many of them the bowl brought to the app. */
class BowlJoins extends BaseWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 1;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Joined by day')
            ->description('New accounts signed up on the bowl page.')
            ->records(fn (): array => BowlStatus::joinsByDay())
            ->columns([
                TextColumn::make('day')->label('Day')->weight('medium'),
                TextColumn::make('joined')->label('Joined')->alignEnd(),
                TextColumn::make('new')->label('New')->alignEnd(),
                TextColumn::make('confirmed')->label('Confirmed')->alignEnd(),
            ])
            ->emptyStateHeading('Nobody has joined yet')
            ->paginated(false);
    }
}
