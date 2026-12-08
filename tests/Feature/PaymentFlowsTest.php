<?php

namespace Tests\Feature;

use App\Models\DeliveryOption;
use App\Models\DeliveryWeightRange;
use App\Models\Order;
use App\Models\PickupLocation;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Tests\TestCase;

/**
 * End-to-end payment checks for both providers (Square and PayPal are faked).
 *
 * The rule every test protects: the amount charged, the order's
 * total_amount and items + delivery_fee must always agree, and nothing that
 * can fail may happen after the money is taken.
 */
class PaymentFlowsTest extends TestCase
{
    use RefreshDatabase;

    /** Amounts (in pence) charged through the fake Square client. */
    private array $squareCharges = [];
    private array $squareIdempotencyKeys = [];
    private string $squareStatus = 'COMPLETED';

    /** Amounts (in pounds) PayPal orders were created for. */
    private array $paypalAmounts = [];

    private DeliveryOption $courier;
    private DeliveryOption $postal;
    private PickupLocation $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->courier = DeliveryOption::create(['name' => 'Courier', 'calculated_by' => 'flat_rate', 'rate' => 12]);
        $this->postal = DeliveryOption::create(['name' => 'Postal', 'calculated_by' => 'weight_based', 'rate' => 5.5]);
        DeliveryWeightRange::create(['delivery_option_id' => $this->postal->id, 'min_weight' => 0, 'max_weight' => 2, 'rate' => 5.75]);
        DeliveryWeightRange::create(['delivery_option_id' => $this->postal->id, 'min_weight' => 2.01, 'max_weight' => 15, 'rate' => 8.5]);
        $this->shop = PickupLocation::create([
            'name' => 'Shop', 'address' => '1 High St', 'available_days' => ['Saturday'],
            'start_time' => '09:00', 'end_time' => '17:00', 'interval_minutes' => 30,
        ]);

        $this->fakeSquare();
        $this->fakePayPal();
    }

    // ---------------------------------------------------------------- fakes

    private function fakeSquare(): void
    {
        $test = $this;
        $payments = new class($test) {
            public function __construct(private $test) {}
            public function create($request)
            {
                return $this->test->squareRespond($request);
            }
        };
        $this->app->instance('square.client', (object) ['payments' => $payments]);
    }

    public function squareRespond($request)
    {
        $amount = $request->getAmountMoney()->getAmount();
        $this->squareCharges[] = $amount;
        $this->squareIdempotencyKeys[] = $request->getIdempotencyKey();
        $status = $this->squareStatus;
        $id = 'SQ-PAY-' . count($this->squareCharges);

        $payment = new class($status, $id, $amount) {
            public function __construct(private $status, private $id, private $amount) {}
            public function getStatus() { return $this->status; }
            public function getId() { return $this->id; }
            public function getAmountMoney() { $a = $this->amount; return new class($a) { public function __construct(private $a) {} public function getAmount() { return $this->a; } }; }
        };

        return new class($payment) implements \ArrayAccess {
            public function __construct(private $payment) {}
            public function getPayment() { return $this->payment; }
            public function offsetExists($o): bool { return false; }
            public function offsetGet($o): mixed { return null; }
            public function offsetSet($o, $v): void {}
            public function offsetUnset($o): void {}
        };
    }

    private function fakePayPal(): void
    {
        $mock = Mockery::mock(PayPalClient::class);
        $mock->shouldReceive('setApiCredentials');
        $mock->shouldReceive('getAccessToken')->andReturn(['access_token' => 'test']);
        $mock->shouldReceive('createOrder')->andReturnUsing(function ($payload) {
            $this->paypalAmounts[] = (float) $payload['purchase_units'][0]['amount']['value'];
            return ['id' => 'PP-' . count($this->paypalAmounts), 'status' => 'CREATED'];
        });
        $mock->shouldReceive('capturePaymentOrder')->andReturn(['status' => 'COMPLETED']);
        $this->app->instance(PayPalClient::class, $mock);
    }

    // -------------------------------------------------------------- helpers

    private function item(Product $p, int $qty = 1): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'quantity' => $qty,
            // Deliberately wrong: the server must re-read price/weight/flags from the DB.
            'price' => 0.01, 'weight' => 0, 'pickup_only' => false, 'seasonal' => false,
            'image' => null, 'options' => [], 'pre_order' => false, 'pre_order_expectation' => null,
            'season_start' => null, 'season_end' => null,
        ];
    }

    private function cart(array $lines): array
    {
        $cart = [];
        foreach ($lines as [$product, $qty]) {
            $cart[(string) $product->id] = $this->item($product, $qty);
        }
        return $cart;
    }

    private function customer(): array
    {
        return [
            'customer_email' => 'buyer@example.com',
            'customer_first_name' => 'Buyer',
            'customer_last_name' => 'Person',
            'customer_phone' => '07000000000',
            // Client-sent money values: must always be ignored.
            'total' => 1, 'subtotal' => 1, 'delivery_fee' => 0,
        ];
    }

    private function delivery(DeliveryOption $option): array
    {
        return [
            'delivery_type' => 'delivery', 'delivery_option_id' => $option->id,
            'delivery_address' => '1 Test Road', 'delivery_town' => 'London', 'delivery_postcode' => 'E4 8QT',
        ];
    }

    private function pickup(): array
    {
        return [
            'delivery_type' => 'pickup', 'pickup_location_id' => $this->shop->id,
            'pickup_date' => now()->addDays(5)->toDateString(), 'pickup_time' => '10:00',
        ];
    }

    private function paySquare(array $cart, array $fields, string $token = 'cnon:ok')
    {
        return $this->withSession(['cart' => $cart])
            ->postJson('/checkout/square/create', array_merge($this->customer(), $fields, ['source_id' => $token]));
    }

    private function payPayPal(array $cart, array $fields)
    {
        $create = $this->withSession(['cart' => $cart])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $fields));

        if ($create->status() !== 200) {
            return $create;
        }

        return $this->postJson('/checkout/paypal/capture', array_merge(
            $this->customer(), $fields, ['order_id' => $create->json('orderID')]
        ));
    }

    /** The one invariant: charged == stored total == items + delivery fee. */
    private function assertConsistent(Order $order, float $charged, float $expectedTotal): void
    {
        $items = (float) $order->items()->sum('total_price');
        $this->assertEqualsWithDelta($expectedTotal, $charged, 0.001, 'amount charged');
        $this->assertEqualsWithDelta($expectedTotal, (float) $order->total_amount, 0.001, 'stored total');
        $this->assertEqualsWithDelta($items + (float) $order->delivery_fee, (float) $order->total_amount, 0.001, 'items + fee');
        $this->assertSame('paid', $order->payment_status);
    }

    // ------------------------------------------------- amounts: both providers

    public static function scenarios(): array
    {
        // [description, lines (price, weight, qty), delivery (null=pickup | courier | postal), expected total]
        return [
            'pickup, one item'                 => [[[24, 4, 1]], null, 24.00],
            'pickup, several items'            => [[[24, 4, 2], [3.6, 0.5, 3]], null, 58.80],
            'courier flat rate'                => [[[24, 4, 1]], 'courier', 36.00],
            'postal, light (range 1)'          => [[[10, 0.5, 2]], 'postal', 25.75],
            'postal, heavy (range 2)'          => [[[24, 4, 1]], 'postal', 32.50],
            'postal, over all ranges: default' => [[[24, 20, 1]], 'postal', 29.50],
            'pence rounding'                   => [[[3.33, 0.1, 3]], 'courier', 21.99],
        ];
    }

    /** @dataProvider scenarios */
    public function test_square_charges_and_records_the_right_amount(array $lines, ?string $delivery, float $expected): void
    {
        [$cart, $fields] = $this->build($lines, $delivery);

        $res = $this->paySquare($cart, $fields)->assertOk()->assertJson(['status' => 'success']);

        $order = Order::findOrFail($res->json('order_id'));
        $this->assertConsistent($order, $this->squareCharges[0] / 100, $expected);
        $this->assertSame('square', $order->payment_method);
        $this->assertSame(count($lines), $order->items()->count());
    }

    /** @dataProvider scenarios */
    public function test_paypal_charges_and_records_the_right_amount(array $lines, ?string $delivery, float $expected): void
    {
        [$cart, $fields] = $this->build($lines, $delivery);

        $this->payPayPal($cart, $fields)->assertOk()->assertJson(['status' => 'success']);

        $order = Order::where('payment_method', 'paypal')->firstOrFail();
        $this->assertConsistent($order, $this->paypalAmounts[0], $expected);
        $this->assertSame(count($lines), $order->items()->count());
    }

    private function build(array $lines, ?string $delivery): array
    {
        $cartLines = [];
        foreach ($lines as [$price, $weight, $qty]) {
            $cartLines[] = [Product::factory()->create(['base_price' => $price, 'weight' => $weight, 'pickup_only' => false, 'seasonal' => false]), $qty];
        }
        $fields = match ($delivery) {
            'courier' => $this->delivery($this->courier),
            'postal' => $this->delivery($this->postal),
            default => $this->pickup(),
        };
        return [$this->cart($cartLines), $fields];
    }

    // ------------------------------------- nothing is charged for a bad order

    public static function invalidRequests(): array
    {
        return [
            'delivery without option'     => [['delivery_option_id' => null]],
            'delivery, unknown option'    => [['delivery_option_id' => 999]],
            'delivery without address'    => [['delivery_address' => '']],
            'delivery without postcode'   => [['delivery_postcode' => '']],
            'no email'                    => [['customer_email' => '']],
            'bad email'                   => [['customer_email' => 'not-an-email']],
            'no delivery type'            => [['delivery_type' => '']],
            'made-up delivery type'       => [['delivery_type' => 'teleport']],
        ];
    }

    /** @dataProvider invalidRequests */
    public function test_square_charges_nothing_for_an_invalid_order(array $override): void
    {
        $p = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);
        $fields = array_merge($this->delivery($this->courier), $override);

        $this->withSession(['cart' => $this->cart([[$p, 1]])])
            ->postJson('/checkout/square/create', array_merge($this->customer(), ['source_id' => 'cnon:ok'], $fields))
            ->assertStatus(422);

        $this->assertSame([], $this->squareCharges, 'Square must not be charged');
        $this->assertSame(0, Order::count());
    }

    /** @dataProvider invalidRequests */
    public function test_paypal_creates_nothing_for_an_invalid_order(array $override): void
    {
        $p = Product::factory()->create(['base_price' => 24, 'pickup_only' => false]);
        $fields = array_merge($this->delivery($this->courier), $override);

        $this->withSession(['cart' => $this->cart([[$p, 1]])])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $fields))
            ->assertStatus(422);

        $this->assertSame([], $this->paypalAmounts, 'No PayPal order may be created');
        $this->assertSame(0, Order::count());
    }

    public function test_phone_is_optional_for_both_providers(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);

        $res = $this->paySquare($this->cart([[$p, 1]]), array_merge($this->pickup(), ['customer_phone' => '']))
            ->assertOk()->assertJson(['status' => 'success']);
        $this->assertNull(Order::findOrFail($res->json('order_id'))->customer_phone);

        $this->payPayPal($this->cart([[$p, 1]]), array_merge($this->pickup(), ['customer_phone' => null]))
            ->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame(2, Order::where('payment_status', 'paid')->count());
    }

    public function test_pickup_without_location_or_date_is_rejected_by_both(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        foreach ([['pickup_location_id' => null], ['pickup_date' => null]] as $override) {
            $fields = array_merge($this->pickup(), $override);
            $this->paySquare($this->cart([[$p, 1]]), $fields)->assertStatus(422);
            $this->withSession(['cart' => $this->cart([[$p, 1]])])
                ->postJson('/checkout/paypal/create', array_merge($this->customer(), $fields))->assertStatus(422);
        }
        $this->assertSame([], $this->squareCharges);
        $this->assertSame([], $this->paypalAmounts);
    }

    public function test_pickup_only_product_cannot_be_delivered_by_either(): void
    {
        $p = Product::factory()->create(['base_price' => 24, 'pickup_only' => true]);
        $cart = $this->cart([[$p, 1]]); // session snapshot says pickup_only=false: DB must win

        $this->paySquare($cart, $this->delivery($this->courier))->assertStatus(422);
        $this->withSession(['cart' => $cart])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $this->delivery($this->courier)))
            ->assertStatus(422);

        $this->assertSame([], $this->squareCharges);
        $this->assertSame([], $this->paypalAmounts);
    }

    public function test_seasonal_and_regular_items_cannot_be_paid_together(): void
    {
        $seasonal = Product::factory()->create(['base_price' => 20, 'seasonal' => true, 'pickup_only' => false]);
        $regular = Product::factory()->create(['base_price' => 5, 'seasonal' => false, 'pickup_only' => false]);
        $cart = $this->cart([[$seasonal, 1], [$regular, 1]]);

        $this->paySquare($cart, $this->pickup())->assertStatus(422);
        $this->withSession(['cart' => $cart])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $this->pickup()))
            ->assertStatus(422);

        $this->assertSame([], $this->squareCharges);
        $this->assertSame([], $this->paypalAmounts);
    }

    public function test_empty_cart_charges_nothing(): void
    {
        $this->paySquare([], $this->pickup())->assertStatus(422);
        $this->withSession(['cart' => []])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $this->pickup()))
            ->assertStatus(422);

        $this->assertSame([], $this->squareCharges);
        $this->assertSame([], $this->paypalAmounts);
    }

    public function test_square_without_card_token_charges_nothing(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $this->paySquare($this->cart([[$p, 1]]), $this->pickup(), '')->assertStatus(422);
        $this->assertSame([], $this->squareCharges);
    }

    // ------------------------------------------------- tampering / integrity

    public function test_square_records_the_cart_it_charged_not_a_cart_sent_in_the_request(): void
    {
        $cheap = Product::factory()->create(['base_price' => 2]);
        $dear = Product::factory()->create(['base_price' => 50]);

        $res = $this->withSession(['cart' => $this->cart([[$cheap, 1]])])
            ->postJson('/checkout/square/create', array_merge($this->customer(), $this->pickup(), [
                'source_id' => 'cnon:ok',
                'cart' => $this->cart([[$dear, 3]]),
            ]))->assertOk();

        $order = Order::findOrFail($res->json('order_id'));
        $this->assertConsistent($order, $this->squareCharges[0] / 100, 2.00);
        $this->assertSame($cheap->id, $order->items()->first()->product_id);
    }

    public function test_square_retry_with_the_same_card_token_reuses_the_idempotency_key(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $this->paySquare($this->cart([[$p, 1]]), $this->pickup(), 'cnon:same')->assertOk();
        $this->paySquare($this->cart([[$p, 1]]), $this->pickup(), 'cnon:same');

        $this->assertCount(2, $this->squareIdempotencyKeys);
        $this->assertSame($this->squareIdempotencyKeys[0], $this->squareIdempotencyKeys[1],
            'Square deduplicates on this key, so a retry cannot charge twice');
    }

    public function test_square_declined_payment_creates_no_order(): void
    {
        $this->squareStatus = 'FAILED';
        $p = Product::factory()->create(['base_price' => 24]);

        $this->paySquare($this->cart([[$p, 1]]), $this->pickup())->assertStatus(400);
        $this->assertSame(0, Order::count());
    }

    public function test_paypal_capture_cannot_change_what_was_charged(): void
    {
        $p = Product::factory()->create(['base_price' => 24, 'weight' => 4]);
        $create = $this->withSession(['cart' => $this->cart([[$p, 1]])])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $this->delivery($this->courier)))
            ->assertOk();

        $this->postJson('/checkout/paypal/capture', [
            'order_id' => $create->json('orderID'),
            'delivery_type' => 'delivery',
            'delivery_option_id' => $this->postal->id,
            'cart' => $this->cart([[$p, 10]]),
        ])->assertOk();

        $order = Order::firstOrFail();
        $this->assertConsistent($order, $this->paypalAmounts[0], 36.00);
        $this->assertSame($this->courier->id, $order->delivery_option_id);
        $this->assertSame(1, (int) $order->items()->sum('quantity'));
    }

    public function test_paypal_capture_twice_does_not_duplicate_items(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $create = $this->withSession(['cart' => $this->cart([[$p, 1]])])
            ->postJson('/checkout/paypal/create', array_merge($this->customer(), $this->pickup()))->assertOk();

        $this->postJson('/checkout/paypal/capture', ['order_id' => $create->json('orderID')])->assertOk();
        $this->postJson('/checkout/paypal/capture', ['order_id' => $create->json('orderID')])->assertOk();

        $this->assertSame(1, Order::firstOrFail()->items()->count());
    }

    public function test_paypal_capture_for_unknown_order_is_refused(): void
    {
        $this->postJson('/checkout/paypal/capture', ['order_id' => 'NOT-REAL'])->assertNotFound();
    }

    public function test_paypal_order_stores_phone_instagram_and_notes(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $this->payPayPal($this->cart([[$p, 1]]), array_merge($this->pickup(), [
            'customer_instagram' => '@buyer', 'order_notes' => 'Happy birthday',
        ]))->assertOk();

        $order = Order::firstOrFail();
        $this->assertSame('07000000000', $order->customer_phone);
        $this->assertSame('@buyer', $order->customer_instagram);
        $this->assertSame('Happy birthday', $order->order_notes);
    }

    // ------------------------------------------- unpaid orders and privacy

    public function test_plain_form_post_never_creates_an_unpaid_order(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $this->withSession(['cart' => $this->cart([[$p, 1]])])
            ->post('/checkout/store', array_merge($this->customer(), $this->pickup(), ['payment_method' => '1']))
            ->assertRedirect(route('checkout'));

        $this->assertSame(0, Order::count());
        Mail::assertNothingSent();
    }

    public function test_old_post_checkout_route_is_gone(): void
    {
        $this->postJson('/checkout', [])->assertStatus(405);
    }

    public function test_success_page_is_only_shown_to_the_buyer(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $res = $this->paySquare($this->cart([[$p, 1]]), $this->pickup())->assertOk();
        $id = $res->json('order_id');

        // Same browser (session) that paid: sees the order.
        $this->get("/checkout/success/{$id}")->assertOk()->assertSee('Buyer');

        // Anyone else guessing the number: no personal details.
        $this->flushSession();
        $this->get("/checkout/success/{$id}")->assertRedirect(route('home'));
    }

    public function test_paid_order_sends_customer_and_admin_emails(): void
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $this->paySquare($this->cart([[$p, 1]]), $this->pickup())->assertOk();

        Mail::assertSent(\App\Mail\CustomerOrderMail::class, fn ($m) => $m->hasTo('buyer@example.com'));
        Mail::assertSent(\App\Mail\AdminOrderMail::class);
    }
}
