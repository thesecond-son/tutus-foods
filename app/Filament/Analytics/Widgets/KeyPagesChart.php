<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class KeyPagesChart extends AnalyticsChart
{
    protected ?string $heading = 'Visitors per page';

    protected ?string $description = 'Visitors to each part of the website';

    protected function getData(): array
    {
        $rows = VisitAnalytics::fromFilters($this->pageFilters)->keyPages();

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
