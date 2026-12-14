<?php

namespace App\Filament\Widgets;

use App\Models\Scan;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class ScansPerDayChart extends ChartWidget
{
    public const DAYS = 14;

    protected ?string $heading = 'Scan per hari (14 hari terakhir)';

    protected static ?int $sort = 2;

    /**
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $start = Carbon::today()->subDays(self::DAYS - 1);
        $perDay = Scan::query()
            ->where('created_at', '>=', $start)
            ->get(['created_at'])
            ->countBy(fn (Scan $scan): string => $scan->created_at->toDateString());

        return collect(range(0, self::DAYS - 1))
            ->mapWithKeys(fn (int $offset): array => [
                $start->copy()->addDays($offset)->toDateString() => $perDay->get($start->copy()->addDays($offset)->toDateString(), 0),
            ])
            ->all();
    }

    protected function getData(): array
    {
        $counts = self::counts();

        return [
            'datasets' => [['label' => 'Scan', 'data' => array_values($counts)]],
            'labels' => array_map(fn (string $date): string => Carbon::parse($date)->format('d M'), array_keys($counts)),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
