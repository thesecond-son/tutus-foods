<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only sales figures for the admin Analytics page.
 *
 * Only paid orders count as sales. Orders with an unknown payment method
 * (old junk test rows) are ignored. Everything is plain SQL that runs on
 * both MySQL (local, tests) and SQLite (live); date bucketing is done in PHP.
 */
class SalesAnalytics
{
    public const PAYMENT_METHODS = ['paypal', 'square'];

    public Carbon $from;

    public Carbon $to;

    public function __construct(Carbon|string|null $from = null, Carbon|string|null $to = null)
    {
        $this->to = ($to ? Carbon::parse($to) : now())->copy()->endOfDay();
        $this->from = ($from ? Carbon::parse($from) : $this->to->copy()->subDays(29))->copy()->startOfDay();

        if ($this->from->gt($this->to)) {
            [$this->from, $this->to] = [$this->to->copy()->startOfDay(), $this->from->copy()->endOfDay()];
        }
    }

    /** Build from a Filament page filter array. */
    public static function fromFilters(?array $filters): self
    {
        $filters ??= [];
        $range = $filters['range'] ?? '30';

        if ($range === 'custom') {
            return new self($filters['from'] ?? null, $filters['to'] ?? null);
        }

        $to = now();
        $from = match ($range) {
            '7' => $to->copy()->subDays(6),
            '90' => $to->copy()->subDays(89),
            'year' => $to->copy()->startOfYear(),
            '365' => $to->copy()->subDays(364),
            default => $to->copy()->subDays(29),
        };

        return new self($from, $to);
    }

    public function paidOrders(): Builder
    {
        return Order::query()
            ->where('payment_status', 'paid')
            ->whereIn('payment_method', self::PAYMENT_METHODS)
            ->whereBetween('created_at', [$this->from, $this->to]);
    }

    /** The equal-length period just before this one, for comparison. */
    public function previousPeriod(): self
    {
        $days = $this->from->diffInDays($this->to->copy()->startOfDay()) + 1;
        $prevTo = $this->from->copy()->subDay();

        return new self($prevTo->copy()->subDays($days - 1), $prevTo);
    }

    /** @return array{revenue: float, orders: int, average: float} */
    public function summary(): array
    {
        $row = $this->paidOrders()
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(total_amount), 0) as revenue')
            ->toBase()
            ->first();

        $orders = (int) $row->orders;
        $revenue = round((float) $row->revenue, 2);

        return [
            'revenue' => $revenue,
            'orders' => $orders,
            'average' => $orders ? round($revenue / $orders, 2) : 0.0,
        ];
    }

    /** @return array{customers: int, repeat: int, percent: float} */
    public function repeatCustomers(): array
    {
        $perCustomer = $this->paidOrders()
            ->selectRaw('LOWER(TRIM(customer_email)) as email, COUNT(*) as orders')
            ->groupByRaw('LOWER(TRIM(customer_email))')
            ->toBase()
            ->get();

        $customers = $perCustomer->count();
        $repeat = $perCustomer->where('orders', '>', 1)->count();

        return [
            'customers' => $customers,
            'repeat' => $repeat,
            'percent' => $customers ? round($repeat / $customers * 100, 1) : 0.0,
        ];
    }

    /** PayPal checkouts that were started but never paid. */
    public function abandonedPayPal(): array
    {
        $row = Order::query()
            ->where('payment_method', 'paypal')
            ->where('payment_status', 'pending')
            ->whereBetween('created_at', [$this->from, $this->to])
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(total_amount), 0) as value')
            ->toBase()
            ->first();

        return ['orders' => (int) $row->orders, 'value' => round((float) $row->value, 2)];
    }

    /** 'day', 'week' or 'month', depending on how long the range is. */
    public function grouping(): string
    {
        $days = $this->from->diffInDays($this->to);

        return match (true) {
            $days <= 45 => 'day',
            $days <= 180 => 'week',
            default => 'month',
        };
    }

    /** The day, week or month a date falls in, as a key from bucketLabels(). */
    public function bucketKey(Carbon|string $date): string
    {
        $d = Carbon::parse($date);

        $start = match ($this->grouping()) {
            'day' => $d->copy()->startOfDay(),
            'week' => $d->copy()->startOfWeek(),
            'month' => $d->copy()->startOfMonth(),
        };

        return $start->toDateString();
    }

    /** @return array<string, string> every bucket in the range: key => chart label */
    public function bucketLabels(): array
    {
        $grouping = $this->grouping();
        $labels = [];

        for ($d = Carbon::parse($this->bucketKey($this->from)); $d->lte($this->to); $d = match ($grouping) {
            'day' => $d->copy()->addDay(),
            'week' => $d->copy()->addWeek(),
            'month' => $d->copy()->addMonth(),
        }) {
            $labels[$d->toDateString()] = match ($grouping) {
                'day' => $d->format('j M'),
                'week' => 'w/c '.$d->format('j M'),
                'month' => $d->format('M Y'),
            };
        }

        return $labels;
    }

    /** @return array{labels: list<string>, revenue: list<float>, orders: list<int>} */
    public function overTime(): array
    {
        $buckets = [];
        foreach ($this->bucketLabels() as $key => $label) {
            $buckets[$key] = ['label' => $label, 'revenue' => 0.0, 'orders' => 0];
        }

        foreach ($this->paidOrders()->get(['created_at', 'total_amount']) as $order) {
            $key = $this->bucketKey($order->created_at);
            if (isset($buckets[$key])) {
                $buckets[$key]['revenue'] += (float) $order->total_amount;
                $buckets[$key]['orders']++;
            }
        }

        return [
            'labels' => array_column($buckets, 'label'),
            'revenue' => array_map(fn ($b) => round($b['revenue'], 2), array_values($buckets)),
            'orders' => array_column($buckets, 'orders'),
        ];
    }

    /** Order items belonging to paid orders in the range. */
    protected function paidItems()
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.payment_status', 'paid')
            ->whereIn('orders.payment_method', self::PAYMENT_METHODS)
            ->whereBetween('orders.created_at', [$this->from, $this->to]);
    }

    /**
     * @param  'revenue'|'quantity'  $by
     * @return list<array{name: string, revenue: float, quantity: int}>
     */
    public function topProducts(string $by = 'revenue', int $limit = 10): array
    {
        return $this->paidItems()
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->selectRaw("order_items.product_id, COALESCE(products.name, 'Deleted product') as name, SUM(order_items.total_price) as revenue, SUM(order_items.quantity) as quantity")
            ->groupBy('order_items.product_id', 'products.name')
            ->orderByDesc($by === 'quantity' ? 'quantity' : 'revenue')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'revenue' => round((float) $r->revenue, 2), 'quantity' => (int) $r->quantity])
            ->all();
    }

    /** @return array<string, array{orders: int, revenue: float}> keyed by the column value */
    protected function splitBy(string $column): array
    {
        return $this->paidOrders()
            ->selectRaw("$column as k, COUNT(*) as orders, SUM(total_amount) as revenue")
            ->groupBy($column)
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [$r->k => ['orders' => (int) $r->orders, 'revenue' => round((float) $r->revenue, 2)]])
            ->all();
    }

    public function deliverySplit(): array
    {
        return $this->splitBy('delivery_type');
    }

    public function paymentSplit(): array
    {
        return $this->splitBy('payment_method');
    }

    /** Item revenue from seasonal vs everyday products. @return array{seasonal: float, everyday: float} */
    public function seasonalSplit(): array
    {
        $rows = $this->paidItems()
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->selectRaw('COALESCE(products.seasonal, 0) as seasonal, SUM(order_items.total_price) as revenue')
            ->groupByRaw('COALESCE(products.seasonal, 0)')
            ->get();

        $out = ['seasonal' => 0.0, 'everyday' => 0.0];
        foreach ($rows as $r) {
            $out[(int) $r->seasonal ? 'seasonal' : 'everyday'] += round((float) $r->revenue, 2);
        }

        return $out;
    }

    /**
     * Item revenue per category. A product in two categories counts in both.
     *
     * @return array<string, float>
     */
    public function revenueByCategory(): array
    {
        return $this->paidItems()
            ->join('category_product', 'category_product.product_id', '=', 'order_items.product_id')
            ->join('categories', 'categories.id', '=', 'category_product.category_id')
            ->selectRaw('categories.name as name, SUM(order_items.total_price) as revenue')
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('revenue')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->name => round((float) $r->revenue, 2)])
            ->all();
    }
}
