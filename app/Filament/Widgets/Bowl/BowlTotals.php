<?php

namespace App\Filament\Widgets\Bowl;

use App\Filament\Pages\BowlPickem;
use App\Support\BowlStatus;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The bowl in four numbers, two across on a phone so the list of people is
 * one flick away. A total opens the list on the people it counted.
 */
class BowlTotals extends BaseWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected int|array|null $columns = ['default' => 2, 'lg' => 4];

    protected function getStats(): array
    {
        $totals = BowlStatus::totals();

        return [
            Stat::make('Joined', number_format($totals['joined']))
                ->description('of '.number_format($totals['accounts']).' accounts')
                ->color('gray'),

            Stat::make('Picking', number_format($totals['picked']))
                ->description(number_format($totals['regulars']).' with '.BowlStatus::REGULAR_PICKS.' or more')
                ->url(BowlPickem::showing(BowlStatus::PICKING))
                ->color('success'),

            Stat::make('No picks yet', number_format($totals['idle']))
                ->description('of '.number_format($totals['joined']).' who joined')
                ->url(BowlPickem::showing(BowlStatus::NO_PICKS))
                ->color('warning'),

            Stat::make('Not confirmed', number_format($totals['unconfirmed']))
                ->description(number_format($totals['lapsed']).' off the standings')
                ->url(BowlPickem::showing(BowlStatus::UNCONFIRMED))
                ->color($totals['lapsed'] > 0 ? 'danger' : 'gray'),
        ];
    }
}
