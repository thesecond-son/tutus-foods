<?php

namespace Tests\Feature;

use App\Filament\Analytics\Widgets\VisitStatsOverview;
use App\Models\Order;
use App\Models\PageView;
use App\Models\Product;
use App\Models\User;
use App\Support\VisitAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VisitTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function browse(string $url, array $headers = [])
    {
        $this->flushHeaders();

        return $this->withHeaders(['User-Agent' => self::BROWSER] + $headers)->get($url);
    }

    public function test_shop_and_product_views_are_recorded_without_personal_data(): void
    {
        $product = Product::factory()->create();

        $this->browse('/products', ['Referer' => 'https://www.google.co.uk/'])->assertOk();
        $this->browse('/product/'.$product->slug)->assertOk();

        $this->assertSame(2, PageView::count());
        $shop = PageView::where('page_type', 'shop')->first();
        $this->assertSame('Google', $shop->source);
        $this->assertSame(64, strlen($shop->visitor_hash));
        $this->assertStringNotContainsString('127.0.0.1', json_encode(PageView::all()->toArray()));

        $view = PageView::where('page_type', 'product')->first();
        $this->assertSame($product->slug, $view->subject);
        $this->assertSame($shop->visitor_hash, $view->visitor_hash, 'same visitor on the same day');
    }

    public function test_visitor_code_changes_each_day(): void
    {
        $this->browse('/products');
        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->browse('/products');

        $this->assertSame(2, PageView::distinct()->count('visitor_hash'));
    }

    public function test_bots_staff_json_admin_and_errors_are_not_counted(): void
    {
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->get('/products');
        $this->withHeaders(['User-Agent' => ''])->get('/products');
        $this->browse('/cart/count', ['Accept' => 'application/json']);
        $this->browse('/product/does-not-exist');
        $this->browse('/products', ['Sec-Purpose' => 'prefetch']);

        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'baker', 'guard_name' => 'web']));
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::BROWSER])->get('/products');
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::BROWSER])->get('/dashboard');

        $this->assertSame(0, PageView::count());
    }

    public function test_sources_are_named_in_plain_words(): void
    {
        $cases = [
            ['https://l.instagram.com/?u=x', 'Instagram'],
            ['https://m.facebook.com/', 'Facebook'],
            ['https://www.bing.com/search?q=cake', 'Bing'],
            ['https://localhost/cart', 'Internal'],
            ['https://somebakeryblog.co.uk/post', 'somebakeryblog.co.uk'],
        ];
        foreach ($cases as [$referer]) {
            $this->browse('/products', ['Referer' => $referer]);
        }
        $this->browse('/products');
        $this->browse('/products?utm_source=tiktok');

        $this->assertSame(
            ['Instagram', 'Facebook', 'Bing', 'Internal', 'somebakeryblog.co.uk', 'Direct', 'TikTok'],
            PageView::orderBy('id')->pluck('source')->all()
        );
    }

    protected function pageView(string $type, string $visitor, array $extra = []): void
    {
        PageView::create(array_merge([
            'page_type' => $type, 'path' => '/'.$type, 'visitor_hash' => hash('sha256', $visitor),
            'source' => 'Direct', 'created_at' => now()->subDays(2),
        ], $extra));
    }

    public function test_visit_figures_funnel_sources_and_top_lists(): void
    {
        Product::factory()->create(['name' => 'Choc Cake', 'slug' => 'choc-cake']);

        foreach (['a', 'b', 'c'] as $v) {
            $this->pageView('home', $v, ['source' => 'Google']);
        }
        $this->pageView('home', 'a', ['source' => 'Internal']);
        $this->pageView('christmas', 'a');
        $this->pageView('shop', 'b');
        $this->pageView('product', 'a', ['subject' => 'choc-cake']);
        $this->pageView('product', 'b', ['subject' => 'choc-cake']);
        $this->pageView('product', 'b', ['subject' => 'gone-product']);
        $this->pageView('checkout', 'a');
        $this->pageView('blog_post', 'c', ['subject' => 'my-post']);
        $this->pageView('home', 'old', ['created_at' => now()->subDays(60)]);

        $v = VisitAnalytics::fromFilters(['range' => '30']);

        $this->assertSame(['visitors' => 3, 'views' => 11, 'blog_views' => 1, 'buyers_percent' => 0.0], $v->summary());
        $this->assertSame(
            ['Home page' => 3, 'Shop (any)' => 2, 'Product' => 2, 'Cart' => 0, 'Checkout' => 1, 'Order confirmed' => 0],
            $v->funnel()
        );
        $this->assertSame(['Choc Cake' => 2, 'gone-product' => 1], $v->topProducts());
        $this->assertSame(['my-post' => 1], $v->topBlogPosts());
        $this->assertSame(['Direct' => 3, 'Google' => 3], $v->sources());
        $this->assertSame(3, $v->keyPages()['Home page']);

        $t = $v->overTime();
        $this->assertCount(30, $t['labels']);
        $this->assertSame(3, $t['visitors'][27]);
    }

    public function test_visitors_who_ordered_uses_paid_orders(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $v) {
            $this->pageView('home', $v);
        }
        foreach (['paid', 'pending'] as $status) {
            $order = new Order([
                'order_number' => 'T-'.Str::random(6), 'customer_email' => 'x@example.com', 'customer_first_name' => 'A',
                'customer_last_name' => 'B', 'customer_phone' => '1', 'delivery_type' => 'pickup', 'delivery_fee' => 0,
                'total_amount' => 10, 'payment_method' => 'square', 'payment_status' => $status,
            ]);
            $order->created_at = now()->subDay();
            $order->save();
        }

        $this->assertSame(25.0, VisitAnalytics::fromFilters([])->summary()['buyers_percent']);
    }

    public function test_visit_widget_renders_for_admin(): void
    {
        $this->pageView('home', 'a');
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
        $this->actingAs($admin);

        Livewire::test(VisitStatsOverview::class, ['pageFilters' => ['range' => '30']])
            ->assertSee('Website visitors')
            ->assertSee('Visitors');
    }
}
