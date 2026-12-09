<?php

namespace App\Filament\Analytics\Widgets;

class CategoryRevenueChart extends AnalyticsChart
{
    protected ?string $heading = 'Sales by category';

    protected ?string $description = 'Sales (£) from items. A product listed in two categories counts in both.';

    protected function getData(): array
    {
        $rows = $this->analytics()->revenueByCategory();

        return [
            'datasets' => [['label' => 'Sales (£)', 'data' => array_values($rows), 'backgroundColor' => '#d97706']],
            'labels' => array_keys($rows),
        ];
    }

    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]]];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
