<?php

namespace App\Filament\Analytics\Widgets;

class DeliveryPickupChart extends AnalyticsChart
{
    protected ?string $heading = 'Delivery or collection';

    protected ?string $description = 'Number of paid orders';

    protected function getData(): array
    {
        $split = $this->analytics()->deliverySplit();

        return $this->doughnut([
            'Delivery' => $split['delivery']['orders'] ?? 0,
            'Collection' => $split['pickup']['orders'] ?? 0,
        ], 'Orders');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
