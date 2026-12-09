<?php

namespace App\Filament\Analytics\Widgets;

class SeasonalSalesChart extends AnalyticsChart
{
    protected ?string $heading = 'Seasonal or everyday products';

    protected ?string $description = 'Sales (£) from items, not counting delivery';

    protected function getData(): array
    {
        $split = $this->analytics()->seasonalSplit();

        return $this->doughnut([
            'Seasonal' => $split['seasonal'],
            'Everyday' => $split['everyday'],
        ], 'Sales (£)');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
