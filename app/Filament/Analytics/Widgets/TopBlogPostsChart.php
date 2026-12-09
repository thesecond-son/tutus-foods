<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;

class TopBlogPostsChart extends AnalyticsChart
{
    protected ?string $heading = 'Most read blog posts';

    protected ?string $description = 'Top 10 blog posts by views';

    protected function getData(): array
    {
        $rows = VisitAnalytics::fromFilters($this->pageFilters)->topBlogPosts();

        return [
            'datasets' => [['label' => 'Views', 'data' => array_values($rows), 'backgroundColor' => '#2563eb']],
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
