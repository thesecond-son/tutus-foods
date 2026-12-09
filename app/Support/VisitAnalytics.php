<?php

namespace App\Support;

use App\Models\PageView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only website visit figures for the admin Analytics page, over the same
 * date range as SalesAnalytics. A "visitor" is counted once per day (the
 * anonymous visitor code changes daily), so a person who comes back on three
 * different days counts as three visitors.
 */
class VisitAnalytics
{
    /** The steps a buyer goes through, in order. */
    public const FUNNEL = [
        'home' => 'Home page',
        'shop' => 'Shop (any)',
        'product' => 'Product',
        'cart' => 'Cart',
        'checkout' => 'Checkout',
        'order_confirmed' => 'Order confirmed',
    ];

    public function __construct(public SalesAnalytics $range) {}

    public static function fromFilters(?array $filters): self
    {
        return new self(SalesAnalytics::fromFilters($filters));
    }

    public function views(): Builder
    {
        return PageView::query()->whereBetween('created_at', [$this->range->from, $this->range->to]);
    }

    /** @return array{visitors: int, views: int, blog_views: int, buyers_percent: float} */
    public function summary(): array
    {
        $visitors = (int) $this->views()->distinct()->count('visitor_hash');
        $orders = $this->range->summary()['orders'];

        return [
            'visitors' => $visitors,
            'views' => (int) $this->views()->count(),
            'blog_views' => (int) $this->views()->where('page_type', 'blog_post')->count(),
            // Share of visitors who placed a paid order (orders / visitors).
            'buyers_percent' => $visitors ? round(min($orders, $visitors) / $visitors * 100, 1) : 0.0,
        ];
    }

    public function previousPeriod(): self
    {
        return new self($this->range->previousPeriod());
    }

    /** @return array{labels: list<string>, visitors: list<int>, orders: list<int>} */
    public function overTime(): array
    {
        $labels = $this->range->bucketLabels();
        $visitors = array_fill_keys(array_keys($labels), []);

        foreach ($this->views()->get(['created_at', 'visitor_hash']) as $view) {
            $key = $this->range->bucketKey($view->created_at);
            if (isset($visitors[$key])) {
                $visitors[$key][$view->visitor_hash] = true;
            }
        }

        return [
            'labels' => array_values($labels),
            'visitors' => array_values(array_map('count', $visitors)),
            'orders' => $this->range->overTime()['orders'],
        ];
    }

    /** Visitors at each step of the buying journey. @return array<string, int> label => visitors */
    public function funnel(): array
    {
        $counts = $this->visitorsByPageType();
        $out = [];
        foreach (self::FUNNEL as $type => $label) {
            $out[$label] = $type === 'shop'
                ? (int) $this->views()->whereIn('page_type', ['shop', 'christmas'])->distinct()->count('visitor_hash')
                : ($counts[$type] ?? 0);
        }

        return $out;
    }

    /** @return array<string, int> page label => visitors, busiest first */
    public function keyPages(): array
    {
        $counts = $this->visitorsByPageType();
        $out = [];
        foreach (PageView::PAGE_TYPES as $type => $label) {
            if (! empty($counts[$type])) {
                $out[$label] = $counts[$type];
            }
        }
        arsort($out);

        return $out;
    }

    /** @return array<string, int> page_type => distinct visitors */
    protected function visitorsByPageType(): array
    {
        return $this->views()
            ->selectRaw('page_type, COUNT(DISTINCT visitor_hash) as visitors')
            ->groupBy('page_type')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [$r->page_type => (int) $r->visitors])
            ->all();
    }

    /** @return array<string, int> product name => views */
    public function topProducts(int $limit = 10): array
    {
        return $this->topSubjects('product', 'products', 'name', $limit);
    }

    /** @return array<string, int> blog post title => views */
    public function topBlogPosts(int $limit = 10): array
    {
        return $this->topSubjects('blog_post', 'blogs', 'title', $limit);
    }

    protected function topSubjects(string $type, string $table, string $column, int $limit): array
    {
        return DB::table('page_views')
            ->leftJoin($table, "$table.slug", '=', 'page_views.subject')
            ->where('page_views.page_type', $type)
            ->whereBetween('page_views.created_at', [$this->range->from, $this->range->to])
            ->selectRaw("page_views.subject as slug, MAX($table.$column) as name, COUNT(*) as views")
            ->groupBy('page_views.subject')
            ->orderByDesc('views')
            ->orderBy('page_views.subject')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn ($r) => [($r->name ?? $r->slug) => (int) $r->views])
            ->all();
    }

    /**
     * Visitors by where they came from. Clicks within the site are left out.
     *
     * @return array<string, int>
     */
    public function sources(int $limit = 8): array
    {
        $rows = $this->views()
            ->where('source', '!=', 'Internal')
            ->selectRaw('source, COUNT(DISTINCT visitor_hash) as visitors')
            ->groupBy('source')
            ->orderByDesc('visitors')
            ->orderBy('source')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [$r->source => (int) $r->visitors])
            ->all();

        if (count($rows) > $limit) {
            $top = array_slice($rows, 0, $limit - 1, true);
            $top['Other websites'] = array_sum(array_slice($rows, $limit - 1));

            return $top;
        }

        return $rows;
    }
}
