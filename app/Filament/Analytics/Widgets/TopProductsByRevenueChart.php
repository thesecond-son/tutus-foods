<?php

namespace App\Filament\Analytics\Widgets;

class TopProductsByRevenueChart extends AnalyticsChart
{
    protected ?string $heading = 'Best sellers by money taken';

    protected ?string $description = 'Top 10 products';

    protected function getData(): array
    {
        $rows = $this->analytics()->topProducts('revenue');

        return [
            'datasets' => [['label' => 'Sales (£)', 'data' => array_column($rows, 'revenue'), 'backgroundColor' => '#d97706']],
            'labels' => array_column($rows, 'name'),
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
