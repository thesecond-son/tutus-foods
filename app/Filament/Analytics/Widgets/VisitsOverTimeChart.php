<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class VisitsOverTimeChart extends AnalyticsChart
{
    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string
    {
        return 'Visitors and orders over time (by '.$this->analytics()->grouping().')';
    }

    protected function getData(): array
    {
        $data = VisitAnalytics::fromFilters($this->pageFilters)->overTime();

        return [
            'datasets' => [
                ['label' => 'Visitors', 'data' => $data['visitors'], 'borderColor' => '#2563eb', 'backgroundColor' => '#2563eb'],
                ['label' => 'Paid orders', 'data' => $data['orders'], 'borderColor' => '#d97706', 'backgroundColor' => '#d97706'],
            ],
            'labels' => $data['labels'],
        ];
    }

    protected function getOptions(): array
    {
        return ['scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
