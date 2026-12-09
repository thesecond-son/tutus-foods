<?php

namespace Tests\Feature;

use App\Filament\Analytics\Widgets\SalesStatsOverview;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Support\SalesAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function userWithRole(?string $role): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));
        }

        return $user;
    }

    protected function order(array $attrs = [], array $items = []): Order
    {
        $order = new Order(array_merge([
            'order_number' => 'T-'.Str::random(8),
            'customer_email' => 'a@example.com',
            'customer_first_name' => 'A',
            'customer_last_name' => 'B',
            'customer_phone' => '0700',
            'delivery_type' => 'pickup',
            'delivery_fee' => 0,
            'total_amount' => 10,
            'payment_method' => 'square',
            'payment_status' => 'paid',
        ], $attrs));
        $order->created_at = $attrs['created_at'] ?? now()->subDays(2);
        $order->save();

        foreach ($items as [$product, $qty, $total]) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id,
                'quantity' => $qty, 'unit_price' => $total / $qty, 'total_price' => $total,
            ]);
        }

        return $order;
    }

    public function test_summary_counts_only_paid_orders_in_range(): void
    {
        $this->order(['total_amount' => 20]);
        $this->order(['total_amount' => 40, 'payment_method' => 'paypal', 'customer_email' => 'b@example.com']);
        $this->order(['total_amount' => 999, 'payment_status' => 'pending', 'payment_method' => 'paypal']);
        $this->order(['total_amount' => 999, 'payment_status' => 'failed']);
        $this->order(['total_amount' => 999, 'created_at' => now()->subDays(60)]);

        $s = SalesAnalytics::fromFilters(['range' => '30'])->summary();

        $this->assertSame(60.0, $s['revenue']);
        $this->assertSame(2, $s['orders']);
        $this->assertSame(30.0, $s['average']);
    }

    public function test_previous_period_comparison(): void
    {
        $this->order(['total_amount' => 15, 'created_at' => now()->subDays(40)]);

        $a = SalesAnalytics::fromFilters(['range' => '30']);
        $this->assertSame(15.0, $a->previousPeriod()->summary()['revenue']);
        $this->assertSame(0.0, $a->summary()['revenue']);
    }

    public function test_repeat_customers_ignore_case_and_unpaid_orders(): void
    {
        $this->order(['customer_email' => 'Jo@Example.com']);
        $this->order(['customer_email' => 'jo@example.com']);
        $this->order(['customer_email' => 'sam@example.com']);
        $this->order(['customer_email' => 'sam@example.com', 'payment_status' => 'pending']);

        $r = SalesAnalytics::fromFilters([])->repeatCustomers();

        $this->assertSame(2, $r['customers']);
        $this->assertSame(1, $r['repeat']);
        $this->assertSame(50.0, $r['percent']);
    }

    public function test_abandoned_paypal_counts_pending_paypal_only(): void
    {
        $this->order(['payment_method' => 'paypal', 'payment_status' => 'pending', 'total_amount' => 25]);
        $this->order(['payment_method' => 'paypal', 'payment_status' => 'paid']);
        $this->order(['payment_method' => 'square', 'payment_status' => 'pending']);

        $this->assertSame(['orders' => 1, 'value' => 25.0], SalesAnalytics::fromFilters([])->abandonedPayPal());
    }

    public function test_products_categories_and_seasonal_split(): void
    {
        $cake = Product::factory()->create(['name' => 'Cake']);
        $pud = Product::factory()->create(['name' => 'Pudding', 'seasonal' => true]);
        $cat = Category::create(['name' => 'Cakes']);
        $cake->categories()->attach($cat);

        $this->order([], [[$cake, 1, 30], [$pud, 5, 20]]);
        $this->order(['payment_status' => 'pending'], [[$cake, 100, 1000]]);

        $a = SalesAnalytics::fromFilters([]);

        $this->assertSame('Cake', $a->topProducts('revenue')[0]['name']);
        $this->assertSame('Pudding', $a->topProducts('quantity')[0]['name']);
        $this->assertSame(5, $a->topProducts('quantity')[0]['quantity']);
        $this->assertSame(['seasonal' => 20.0, 'everyday' => 30.0], $a->seasonalSplit());
        $this->assertSame(['Cakes' => 30.0], $a->revenueByCategory());
    }

    public function test_delivery_and_payment_splits_and_over_time(): void
    {
        $this->order(['delivery_type' => 'delivery', 'payment_method' => 'paypal', 'total_amount' => 12, 'created_at' => now()->subDay()]);
        $this->order(['total_amount' => 8, 'created_at' => now()->subDay()]);
        $this->order(['delivery_type' => 'delivery', 'payment_status' => 'failed']);

        $a = SalesAnalytics::fromFilters(['range' => '7']);

        $this->assertSame(1, $a->deliverySplit()['delivery']['orders']);
        $this->assertSame(1, $a->deliverySplit()['pickup']['orders']);
        $this->assertSame(12.0, $a->paymentSplit()['paypal']['revenue']);

        $t = $a->overTime();
        $this->assertSame('day', $a->grouping());
        $this->assertCount(7, $t['labels']);
        $this->assertSame(20.0, $t['revenue'][5]);
        $this->assertSame(2, $t['orders'][5]);
    }

    public function test_custom_range_and_month_grouping(): void
    {
        $a = SalesAnalytics::fromFilters(['range' => 'custom', 'from' => '2026-01-01', 'to' => '2026-12-09']);
        $this->assertSame('month', $a->grouping());
        $this->assertCount(12, $a->overTime()['labels']);
    }

    public function test_admin_can_open_analytics_with_data(): void
    {
        $this->order(['total_amount' => 42]);

        $this->actingAs($this->userWithRole('admin'))->get('/dashboard/analytics')->assertOk()->assertSee('Analytics');

        Livewire::test(SalesStatsOverview::class, ['pageFilters' => ['range' => '30']])->assertSee('£42.00');
    }

    /**
     * Regression: chart refreshes and filter changes reach Livewire by component
     * name, not class. Unregistered widgets threw "Unable to find component" and
     * showed the "Error while loading page" pop-up.
     */
    public function test_widgets_can_be_found_by_livewire_name(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        \Filament\Facades\Filament::setCurrentPanel('admin');
        \Filament\Facades\Filament::getCurrentPanel()->register();

        foreach (\App\Filament\Pages\Analytics::WIDGETS as $class) {
            $name = app(\Livewire\Mechanisms\ComponentRegistry::class)->getName($class);
            Livewire::test($name, ['pageFilters' => ['range' => '30']])->assertOk();
        }
    }

    public function test_baker_cannot_open_analytics(): void
    {
        $this->actingAs($this->userWithRole('baker'))->get('/dashboard/analytics')->assertForbidden();
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/dashboard/analytics')->assertRedirect('/dashboard/login');
    }
}
