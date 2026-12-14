<?php

namespace App\Filament\Widgets;

use App\Models\Finding;
use Filament\Widgets\ChartWidget;

class FindingsBySeverityChart extends ChartWidget
{
    /** @var array<string, string> */
    public const SEVERITIES = ['critical' => 'Kritis', 'high' => 'Tinggi', 'medium' => 'Sedang', 'low' => 'Rendah', 'info' => 'Info'];

    protected ?string $heading = 'Temuan per tingkat bahaya';

    protected static ?int $sort = 3;

    /**
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = Finding::query()->toBase()
            ->selectRaw('severity, count(*) as total')
            ->groupBy('severity')
            ->pluck('total', 'severity');

        return collect(self::SEVERITIES)
            ->mapWithKeys(fn (string $label, string $severity): array => [$severity => (int) $counts->get($severity, 0)])
            ->all();
    }

    protected function getData(): array
    {
        return [
            'datasets' => [['label' => 'Temuan', 'data' => array_values(self::counts())]],
            'labels' => array_values(self::SEVERITIES),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
