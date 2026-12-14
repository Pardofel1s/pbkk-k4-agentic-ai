<?php

namespace App\Filament\Widgets;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Aggregate counts only: no client content is shown on the admin dashboard.
 */
class PlatformStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        return [
            Stat::make('Total pengguna', User::query()->count()),
            Stat::make('Total target', Target::query()->count()),
            Stat::make('Total scan', Scan::query()->count()),
            Stat::make('Temuan terbuka', Finding::query()->whereIn('status', [Finding::OPEN, Finding::CONFIRMED])->count())
                ->description('Status terbuka atau terkonfirmasi'),
        ];
    }
}
