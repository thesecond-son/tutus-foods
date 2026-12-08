<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Tests\TestCase;

class PayPalRecoverCommandTest extends TestCase
{
    use RefreshDatabase;

    private array $statuses = [];
    private array $checked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $mock = Mockery::mock(PayPalClient::class);
        $mock->shouldReceive('setApiCredentials');
        $mock->shouldReceive('getAccessToken')->andReturn(['access_token' => 'test']);
        $mock->shouldReceive('showOrderDetails')->andReturnUsing(function ($id) {
            $this->checked[] = $id;
            if (($this->statuses[$id] ?? null) === 'THROW') {
                throw new \RuntimeException('PayPal down');
            }
            return [
                'status' => $this->statuses[$id] ?? 'CREATED',
                'purchase_units' => [['payments' => ['captures' => [['amount' => ['value' => '24.00']]]]]],
            ];
        });
        $this->app->instance(PayPalClient::class, $mock);
    }

    private function pendingOrder(string $paypalId, $createdAt): Order
    {
        $p = Product::factory()->create(['base_price' => 24]);
        $order = Order::create([
            'order_number' => 'ORD-' . $paypalId,
            'paypal_order_id' => $paypalId,
            'payment_reference' => $paypalId,
            'customer_email' => 'buyer@example.com',
            'customer_first_name' => 'Buyer',
            'customer_last_name' => 'Person',
            'delivery_type' => 'pickup',
            'delivery_fee' => 0,
            'total_amount' => 24,
            'payment_method' => 'paypal',
            'payment_status' => 'pending',
            'status' => 'pending',
            'cart_snapshot' => json_encode([(string) $p->id => ['id' => $p->id, 'quantity' => 1, 'price' => 24, 'options' => []]]),
        ]);
        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }

    public function test_paid_order_is_completed_with_items_and_emails(): void
    {
        $order = $this->pendingOrder('PAID-1', now()->subHour());
        $this->statuses['PAID-1'] = 'COMPLETED';

        $this->artisan('paypal:recover')->assertSuccessful();

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(1, $order->items()->count());
        Mail::assertSent(\App\Mail\CustomerOrderMail::class);
    }

    public function test_unpaid_order_is_left_alone(): void
    {
        $order = $this->pendingOrder('ABANDONED-1', now()->subHour());

        $this->artisan('paypal:recover')->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(0, $order->items()->count());
    }

    public function test_very_recent_and_old_orders_are_not_checked(): void
    {
        $this->pendingOrder('TOO-NEW', now()->subMinutes(2));   // customer may be mid-payment
        $this->pendingOrder('TOO-OLD', now()->subDays(30));     // long abandoned

        $this->artisan('paypal:recover')->assertSuccessful();

        $this->assertSame([], $this->checked);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $order = $this->pendingOrder('PAID-2', now()->subHour());
        $this->statuses['PAID-2'] = 'COMPLETED';

        $this->artisan('paypal:recover', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_one_failing_order_does_not_stop_the_rest(): void
    {
        $this->pendingOrder('BROKEN', now()->subHours(2));
        $good = $this->pendingOrder('PAID-3', now()->subHour());
        $this->statuses['BROKEN'] = 'THROW';
        $this->statuses['PAID-3'] = 'COMPLETED';

        $this->artisan('paypal:recover')->assertSuccessful();

        $this->assertSame('paid', $good->fresh()->payment_status);
    }

    public function test_command_is_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'paypal:recover'));

        $this->assertCount(1, $events);
        $this->assertSame('*/15 * * * *', $events->first()->expression);
    }
}
