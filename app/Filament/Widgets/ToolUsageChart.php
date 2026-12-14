<?php

namespace App\Filament\Widgets;

use App\Models\Tool;
use App\Services\Agent\ToolExecutor;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ToolUsageChart extends ChartWidget
{
    protected ?string $heading = 'Pemakaian tool: berhasil dan gagal';

    protected static ?int $sort = 4;

    /**
     * @return Collection<int, Tool>
     */
    public static function tools(): Collection
    {
        return Tool::query()
            ->withCount([
                'toolCalls as success_count' => fn (Builder $query) => $query->where('status', ToolExecutor::SUCCESS),
                'toolCalls as failed_count' => fn (Builder $query) => $query->where('status', ToolExecutor::FAILED),
            ])
            ->orderBy('nama')
            ->get();
    }

    protected function getData(): array
    {
        $tools = self::tools();

        return [
            'datasets' => [
                ['label' => 'Berhasil', 'data' => $tools->pluck('success_count')->all(), 'backgroundColor' => '#2dd4bf'],
                ['label' => 'Gagal', 'data' => $tools->pluck('failed_count')->all(), 'backgroundColor' => '#f87171'],
            ],
            'labels' => $tools->pluck('nama')->all(),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
