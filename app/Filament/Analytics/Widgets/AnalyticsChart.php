<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\SalesAnalytics;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Shared base for the Analytics page charts. */
abstract class AnalyticsChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected ?string $maxHeight = '300px';

    public const COLORS = ['#d97706', '#2563eb', '#16a34a', '#db2777', '#7c3aed', '#0891b2', '#dc2626', '#65a30d', '#ea580c', '#4b5563'];

    protected function analytics(): SalesAnalytics
    {
        return SalesAnalytics::fromFilters($this->pageFilters);
    }

    /** Doughnut chart data from label => value pairs. */
    protected function doughnut(array $values, string $label): array
    {
        return [
            'datasets' => [[
                'label' => $label,
                'data' => array_values($values),
                'backgroundColor' => array_slice(self::COLORS, 0, max(count($values), 1)),
            ]],
            'labels' => array_keys($values),
        ];
    }
}
