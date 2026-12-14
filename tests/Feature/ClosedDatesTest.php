<?php

namespace Tests\Feature;

use App\Models\BlockedDate;
use App\Models\DeliveryOption;
use App\Models\Order;
use App\Models\PickupLocation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Closed dates (admin "Closed Dates"): no pickups / deliveries on those days,
 * but customers can still place orders.
 */
class ClosedDatesTest extends TestCase
{
    use RefreshDatabase;

    private PickupLocation $shop;
    private Product $product;
    private array $charges = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2026-12-20 10:00:00');

        $this->shop = PickupLocation::create([
            'name' => 'Shop', 'address' => '1 High St',
            'available_days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'start_time' => '09:00', 'end_time' => '17:00', 'interval_minutes' => 30,
        ]);
        $this->product = Product::factory()->create(['base_price' => 24, 'pickup_only' => false, 'seasonal' => false]);

        BlockedDate::create([
            'name' => 'Christmas closure', 'start_date' => '2026-12-18', 'end_date' => '2027-01-04',
            'blocks_pickup' => true, 'blocks_delivery' => true,
        ]);

        $test = $this;
        $this->app->instance('square.client', (object) ['payments' => new class($test) {
            public function __construct(private $test) {}
            public function create($request) { return $this->test->charge($request); }
        }]);
    }

    public function charge($request)
    {
        $this->charges[] = $request->getAmountMoney()->getAmount();
        $payment = new class {
            public function getStatus() { return 'COMPLETED'; }
            public function getId() { return 'SQ-1'; }
            public function getAmountMoney() { return null; }
        };
        return new class($payment) {
            public function __construct(private $p) {}
            public function getPayment() { return $this->p; }
        };
    }

    private function cart(): array
    {
        $p = $this->product;
        return [(string) $p->id => ['id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'image' => null, 'quantity' => 1, 'price' => 24, 'weight' => 1, 'options' => []]];
    }

    private function payPickupOn(string $date)
    {
        return $this->withSession(['cart' => $this->cart()])->postJson('/checkout/square/create', [
            'source_id' => 'cnon:' . $date,
            'customer_email' => 'buyer@example.com', 'customer_first_name' => 'B', 'customer_last_name' => 'P',
            'delivery_type' => 'pickup', 'pickup_location_id' => $this->shop->id, 'pickup_date' => $date, 'pickup_time' => '10:00',
        ]);
    }

    public function test_pickup_on_a_closed_day_is_refused_before_charging(): void
    {
        foreach (['2026-12-18', '2026-12-25', '2027-01-04'] as $closedDay) {
            $this->payPickupOn($closedDay)->assertStatus(422)
                ->assertJsonFragment(['errors' => 'Pickups are not available from 18 December to 4 January. Please choose another pickup date.']);
        }

        $this->assertSame([], $this->charges);
        $this->assertSame(0, Order::count());
    }

    public function test_pickup_after_the_closure_is_accepted(): void
    {
        $this->payPickupOn('2027-01-05')->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame(1, Order::count());
    }

    public function test_closed_days_are_sent_to_the_pickup_calendar(): void
    {
        $html = $this->withSession(['cart' => $this->cart()])->get('/checkout')->assertOk()->getContent();

        $this->assertStringContainsString('...[{"from":"2026-12-18","to":"2027-01-04"}]', $html);
    }

    public function test_delivery_still_allowed_during_closure_with_a_notice(): void
    {
        $courier = DeliveryOption::create(['name' => 'Courier', 'calculated_by' => 'flat_rate', 'rate' => 12]);

        $this->withSession(['cart' => $this->cart()])->get('/checkout')->assertOk()
            ->assertSee('Deliveries are paused until 4 January. You can still order now: your order will be sent out from Tuesday 5 January.', false);

        $this->withSession(['cart' => $this->cart()])->postJson('/checkout/square/create', [
            'source_id' => 'cnon:delivery',
            'customer_email' => 'buyer@example.com', 'customer_first_name' => 'B', 'customer_last_name' => 'P',
            'delivery_type' => 'delivery', 'delivery_option_id' => $courier->id,
            'delivery_address' => '1 Road', 'delivery_town' => 'London', 'delivery_postcode' => 'E4 8QT',
        ])->assertOk()->assertJson(['status' => 'success']);

        $this->assertSame([3600], $this->charges);
    }

    public function test_custom_message_replaces_the_default_notice(): void
    {
        BlockedDate::first()->update(['customer_message' => 'Merry Christmas! Orders go out from 5 January.']);

        $this->withSession(['cart' => $this->cart()])->get('/checkout')->assertOk()
            ->assertSee('Merry Christmas! Orders go out from 5 January.')
            ->assertDontSee('Deliveries are paused until');
    }

    public function test_no_notice_or_block_outside_the_closure(): void
    {
        $this->travelTo('2027-01-10 10:00:00');

        $this->withSession(['cart' => $this->cart()])->get('/checkout')->assertOk()
            ->assertDontSee('Deliveries are paused')
            ->assertSee('...[]', false);

        $this->payPickupOn('2027-01-12')->assertOk();
    }

    public function test_pickup_only_closure_does_not_affect_delivery(): void
    {
        BlockedDate::first()->update(['blocks_delivery' => false]);

        $this->withSession(['cart' => $this->cart()])->get('/checkout')->assertOk()
            ->assertDontSee('Deliveries are paused');
        $this->payPickupOn('2026-12-24')->assertStatus(422);
    }

    public function test_admin_can_open_closed_dates_pages(): void
    {
        $admin = User::factory()->create();
        Role::findOrCreate('admin');
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/dashboard/blocked-dates')->assertOk()->assertSee('Christmas closure');
        $this->actingAs($admin)->get('/dashboard/blocked-dates/create')->assertOk()->assertSee('First closed day');
    }
}
