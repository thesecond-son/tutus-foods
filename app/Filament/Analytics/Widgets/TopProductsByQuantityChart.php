<?php

namespace App\Filament\Analytics\Widgets;

class TopProductsByQuantityChart extends AnalyticsChart
{
    protected ?string $heading = 'Best sellers by number sold';

    protected ?string $description = 'Top 10 products';

    protected function getData(): array
    {
        $rows = $this->analytics()->topProducts('quantity');

        return [
            'datasets' => [['label' => 'Items sold', 'data' => array_column($rows, 'quantity'), 'backgroundColor' => '#d97706']],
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
