<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\PickupLocation;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Products switched off in the admin ("Active" off) must disappear from the
 * shop and must not be purchasable, including from carts that already hold them.
 */
class InactiveProductsTest extends TestCase
{
    use RefreshDatabase;

    private function christmasProducts(): array
    {
        $category = Category::create(['name' => 'Shop Christmas', 'slug' => 'shop-christmas']);
        $on = Product::factory()->create(['name' => 'Merry Loaf Cakes', 'active' => true, 'seasonal' => true]);
        $off = Product::factory()->create(['name' => 'Holly Christmas Treat Box', 'active' => false, 'seasonal' => true]);
        $category->products()->attach([$on->id, $off->id]);

        return [$on, $off];
    }

    private function cartItem(Product $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'image' => $p->image_path, 'quantity' => 1, 'price' => $p->base_price, 'weight' => 0, 'options' => [], 'seasonal' => true];
    }

    public function test_shop_christmas_hides_switched_off_products(): void
    {
        [$on, $off] = $this->christmasProducts();

        $this->get('/products/shop-christmas')->assertOk()
            ->assertSee('Merry Loaf Cakes')
            ->assertDontSee('Holly Christmas Treat Box');
    }

    public function test_switched_off_product_page_and_modal_are_not_found(): void
    {
        [, $off] = $this->christmasProducts();

        $this->get("/product/{$off->slug}")->assertNotFound();
        $this->getJson("/product/{$off->slug}", ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
    }

    public function test_switched_off_product_cannot_be_added_to_cart(): void
    {
        [, $off] = $this->christmasProducts();

        $this->postJson("/cart/add/{$off->id}", ['quantity' => 1])->assertNotFound();
        $this->assertEmpty(session('cart', []));
    }

    public function test_cart_page_removes_items_switched_off_after_adding(): void
    {
        [$on, $off] = $this->christmasProducts();

        $this->withSession(['cart' => [(string) $on->id => $this->cartItem($on), (string) $off->id => $this->cartItem($off)]])
            ->get('/cart')->assertOk()
            ->assertSee('no longer available');

        $this->assertSame([(string) $on->id], array_map('strval', array_keys(session('cart'))));
    }

    public function test_checkout_page_removes_them_and_says_so(): void
    {
        [$on, $off] = $this->christmasProducts();

        $this->withSession(['cart' => [(string) $on->id => $this->cartItem($on), (string) $off->id => $this->cartItem($off)]])
            ->get('/checkout')->assertOk()
            ->assertSee('Holly Christmas Treat Box is no longer available', false);

        $this->assertArrayNotHasKey((string) $off->id, session('cart'));
    }

    public function test_payment_is_refused_if_an_item_was_switched_off_while_paying(): void
    {
        Mail::fake();
        [$on, $off] = $this->christmasProducts();
        $location = PickupLocation::create(['name' => 'Shop', 'address' => '1 High St', 'available_days' => ['Saturday'], 'start_time' => '09:00', 'end_time' => '17:00', 'interval_minutes' => 30]);
        $this->app->instance('square.client', (object) ['payments' => new class {
            public function create($r) { throw new \RuntimeException('Square must not be called'); }
        }]);

        $this->withSession(['cart' => [(string) $on->id => $this->cartItem($on), (string) $off->id => $this->cartItem($off)]])
            ->postJson('/checkout/square/create', [
                'source_id' => 'cnon:ok',
                'customer_email' => 'buyer@example.com', 'customer_first_name' => 'B', 'customer_last_name' => 'P',
                'delivery_type' => 'pickup', 'pickup_location_id' => $location->id, 'pickup_date' => now()->addDays(3)->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['status' => 'failed']);

        $this->withSession(['cart' => [(string) $off->id => $this->cartItem($off)]])
            ->postJson('/checkout/paypal/create', [
                'customer_email' => 'buyer@example.com', 'customer_first_name' => 'B', 'customer_last_name' => 'P',
                'delivery_type' => 'pickup', 'pickup_location_id' => $location->id, 'pickup_date' => now()->addDays(3)->toDateString(),
            ])
            ->assertStatus(422);

        $this->assertSame(0, Order::count());
    }
}
