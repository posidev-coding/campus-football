<?php

namespace App\Filament\Widgets\Bowl;

use App\Support\BowlStatus;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

/** The private groups: how big each one is, and how many of its people are picking. */
class BowlGroups extends BaseWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 1;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Private groups')
            ->records(fn (): array => BowlStatus::groups())
            ->columns([
                TextColumn::make('name')->label('Group')->weight('medium')->wrap()
                    ->description(fn (array $record): ?string => $record['owner']),
                TextColumn::make('members')->label('People')->alignEnd(),
                TextColumn::make('picked')->label('Picking')->alignEnd(),
            ])
            ->emptyStateHeading('No private groups yet')
            ->paginated(false);
    }
}
