<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class BuyingJourneyChart extends AnalyticsChart
{
    protected ?string $heading = 'Buying journey';

    protected ?string $description = 'Visitors who reached each step. Big drops show where people leave.';

    protected function getData(): array
    {
        $rows = VisitAnalytics::fromFilters($this->pageFilters)->funnel();

        return [
            'datasets' => [['label' => 'Visitors', 'data' => array_values($rows), 'backgroundColor' => '#2563eb']],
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
