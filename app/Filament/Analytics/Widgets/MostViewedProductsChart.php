<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class MostViewedProductsChart extends AnalyticsChart
{
    protected ?string $heading = 'Most viewed products';

    protected ?string $description = 'Top 10, including product pop-ups';

    protected function getData(): array
    {
        $rows = VisitAnalytics::fromFilters($this->pageFilters)->topProducts();

        return [
            'datasets' => [['label' => 'Views', 'data' => array_values($rows), 'backgroundColor' => '#2563eb']],
            'labels' => array_keys($rows),
        ];
    }

    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]], 'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
