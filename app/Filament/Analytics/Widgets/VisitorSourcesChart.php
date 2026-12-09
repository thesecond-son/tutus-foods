<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class VisitorSourcesChart extends AnalyticsChart
{
    protected ?string $heading = 'Where visitors come from';

    protected ?string $description = '"Direct" means a typed-in address, a bookmark or an app that hides where it came from.';

    protected function getData(): array
    {
        return $this->doughnut(VisitAnalytics::fromFilters($this->pageFilters)->sources(), 'Visitors');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
