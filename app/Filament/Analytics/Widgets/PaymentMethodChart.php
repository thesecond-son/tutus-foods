<?php

namespace App\Filament\Analytics\Widgets;

class PaymentMethodChart extends AnalyticsChart
{
    protected ?string $heading = 'How customers paid';

    protected ?string $description = 'Number of paid orders';

    protected function getData(): array
    {
        $split = $this->analytics()->paymentSplit();

        return $this->doughnut([
            'Card (Square)' => $split['square']['orders'] ?? 0,
            'PayPal' => $split['paypal']['orders'] ?? 0,
        ], 'Orders');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
