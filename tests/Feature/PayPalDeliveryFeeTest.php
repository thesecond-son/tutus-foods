<?php

namespace Tests\Feature;

use App\Models\DeliveryOption;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Tests\TestCase;

/**
 * Regression: PayPal delivery orders were charged for the items only, because
 * the checkout page never sent delivery_option_id when creating the PayPal
 * order and the server then priced delivery at 0.
 */
class PayPalDeliveryFeeTest extends TestCase
{
    use RefreshDatabase;

    private ?array $paypalOrderPayload = null;

    private function cartFor(Product $product): array
    {
        return [
            (string) $product->id => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'quantity' => 1,
                'price' => $product->base_price,
                'image' => $product->image_path,
                'options' => [],
                'pickup_only' => false,
                'pre_order' => false,
                'pre_order_expectation' => null,
                'weight' => 0,
                'seasonal' => false,
                'season_start' => null,
                'season_end' => null,
            ],
        ];
    }

    private function fakePayPal(): void
    {
        $mock = Mockery::mock(PayPalClient::class);
        $mock->shouldReceive('setApiCredentials');
        $mock->shouldReceive('getAccessToken')->andReturn(['access_token' => 'test']);
        $mock->shouldReceive('createOrder')->andReturnUsing(function ($payload) {
            $this->paypalOrderPayload = $payload;
            return ['id' => 'PAYPAL-TEST-1', 'status' => 'CREATED'];
        });
        $mock->shouldReceive('capturePaymentOrder')->andReturn(['status' => 'COMPLETED']);
        $this->app->instance(PayPalClient::class, $mock);
    }

    private function customer(array $overrides = []): array
    {
        return array_merge([
            'customer_email' => 'test@example.com',
            'customer_first_name' => 'Test',
            'customer_last_name' => 'Customer',
            'customer_phone' => '07000000000',
            'delivery_address' => '1 Test Street',
            'delivery_town' => 'Testtown',
            'delivery_postcode' => 'TE1 1ST',
        ], $overrides);
    }

    /** @test */
    public function paypal_delivery_order_charges_items_plus_delivery_fee()
    {
        $this->fakePayPal();
        $product = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);
        $courier = DeliveryOption::create(['name' => 'Courier', 'calculated_by' => 'flat_rate', 'rate' => 12]);

        $this->withSession(['cart' => $this->cartFor($product)])
            ->postJson('/checkout/paypal/create', $this->customer([
                'delivery_type' => 'delivery',
                'delivery_option_id' => $courier->id,
                // Client-sent totals must be ignored.
                'total' => 24,
                'delivery_fee' => 0,
            ]))
            ->assertOk()
            ->assertJson(['orderID' => 'PAYPAL-TEST-1']);

        $this->assertEquals(36.0, (float) $this->paypalOrderPayload['purchase_units'][0]['amount']['value']);

        $order = Order::where('paypal_order_id', 'PAYPAL-TEST-1')->firstOrFail();
        $this->assertEquals(36.0, (float) $order->total_amount);
        $this->assertEquals(12.0, (float) $order->delivery_fee);
        $this->assertEquals($courier->id, $order->delivery_option_id);
    }

    /** @test */
    public function paypal_delivery_without_a_delivery_option_is_rejected_before_paypal_is_called()
    {
        $this->fakePayPal();
        $product = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);

        $this->withSession(['cart' => $this->cartFor($product)])
            ->postJson('/checkout/paypal/create', $this->customer(['delivery_type' => 'delivery']))
            ->assertStatus(422);

        $this->assertNull($this->paypalOrderPayload, 'PayPal order must not be created');
        $this->assertSame(0, Order::count());
    }

    /** @test */
    public function square_delivery_without_a_delivery_option_is_rejected_before_charging()
    {
        $product = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);

        $this->withSession(['cart' => $this->cartFor($product)])
            ->postJson('/checkout/square/create', $this->customer([
                'delivery_type' => 'delivery',
                'source_id' => 'cnon:card-nonce-ok',
            ]))
            ->assertStatus(422)
            ->assertJson(['status' => 'failed']);
    }

    /** @test */
    public function paypal_capture_keeps_the_delivery_details_that_were_charged()
    {
        $this->fakePayPal();
        $product = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);
        $courier = DeliveryOption::create(['name' => 'Courier', 'calculated_by' => 'flat_rate', 'rate' => 12]);

        $this->withSession(['cart' => $this->cartFor($product)])
            ->postJson('/checkout/paypal/create', $this->customer([
                'delivery_type' => 'delivery',
                'delivery_option_id' => $courier->id,
            ]))->assertOk();

        // Capture request tries to switch to pickup / drop the fee.
        $this->postJson('/checkout/paypal/capture', [
            'order_id' => 'PAYPAL-TEST-1',
            'delivery_type' => 'pickup',
            'delivery_option_id' => null,
        ])->assertOk();

        $order = Order::where('paypal_order_id', 'PAYPAL-TEST-1')->firstOrFail();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('delivery', $order->delivery_type);
        $this->assertEquals(12.0, (float) $order->delivery_fee);
        $this->assertEquals(36.0, (float) $order->total_amount);
        $this->assertSame(1, $order->items()->count());
    }

    /** @test */
    public function checkout_page_sends_the_delivery_option_when_creating_the_paypal_order()
    {
        $product = Product::factory()->create(['pickup_only' => false]);

        $html = $this->withSession(['cart' => $this->cartFor($product)])->get('/checkout')->assertOk()->getContent();

        $start = strpos($html, 'createOrder: function');
        $end = strpos($html, 'onApprove: function', $start);
        $this->assertNotFalse($start);
        $createOrder = substr($html, $start, $end - $start);

        // Check the JSON body actually sent to the server, not just any mention.
        $bodyStart = strpos($createOrder, 'body: JSON.stringify({');
        $this->assertNotFalse($bodyStart);
        $body = substr($createOrder, $bodyStart);
        $this->assertMatchesRegularExpression('/^\s*delivery_option_id\s*:/m', $body);
    }
}
