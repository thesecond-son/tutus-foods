<?php

namespace App\Filament\Analytics\Widgets;

class SalesOverTimeChart extends AnalyticsChart
{
    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string
    {
        return 'Sales over time (by '.$this->analytics()->grouping().')';
    }

    protected function getData(): array
    {
        $data = $this->analytics()->overTime();

        return [
            'datasets' => [
                ['label' => 'Sales (£)', 'data' => $data['revenue'], 'borderColor' => '#d97706', 'backgroundColor' => '#d97706', 'yAxisID' => 'y'],
                ['label' => 'Paid orders', 'data' => $data['orders'], 'borderColor' => '#2563eb', 'backgroundColor' => '#2563eb', 'yAxisID' => 'y1'],
            ],
            'labels' => $data['labels'],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'y' => ['type' => 'linear', 'position' => 'left', 'beginAtZero' => true, 'title' => ['display' => true, 'text' => 'Sales (£)']],
                'y1' => ['type' => 'linear', 'position' => 'right', 'beginAtZero' => true, 'grid' => ['drawOnChartArea' => false], 'ticks' => ['precision' => 0], 'title' => ['display' => true, 'text' => 'Orders']],
            ],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
