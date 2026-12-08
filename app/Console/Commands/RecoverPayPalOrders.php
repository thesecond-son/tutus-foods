<?php

namespace App\Console\Commands;

use App\Mail\AdminOrderMail;
use App\Mail\CustomerOrderMail;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Srmklive\PayPal\Services\PayPal as PayPalClient;

/**
 * Finds PayPal orders the customer paid for (PayPal says COMPLETED) that were
 * never completed on our side, e.g. the browser closed or our server failed
 * right after the capture. Scheduled every 15 minutes in routes/console.php.
 */
class RecoverPayPalOrders extends Command
{
    protected $signature = 'paypal:recover {--dry-run} {--days=7 : Only look at orders created in this many days}';
    protected $description = 'Recover PayPal orders that were paid but not completed locally';

    /** Leave orders this young alone: the customer's own capture may still be running. */
    private const MIN_AGE_MINUTES = 15;

    private const ADMIN_EMAILS = ['info@tutuscupcakes.com', 'rominiyifatinikun@gmail.com'];

    public function handle(): int
    {
        $orders = Order::where('payment_method', 'paypal')
            ->where('payment_status', 'pending')
            ->whereNotNull('paypal_order_id')
            ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
            ->where('created_at', '<=', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->get();

        if ($orders->isEmpty()) {
            $this->info('No PayPal orders to recover.');
            return self::SUCCESS;
        }

        $provider = app(PayPalClient::class);
        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();

        foreach ($orders as $order) {
            // One bad order must never stop the others from being checked.
            try {
                $this->recover($provider, $order);
            } catch (\Throwable $e) {
                Log::error('paypal:recover failed for order', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                $this->error("Order {$order->id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function recover($provider, Order $order): void
    {
        $this->info("Checking PayPal order {$order->paypal_order_id}");

        $details = $provider->showOrderDetails($order->paypal_order_id);

        if (($details['status'] ?? null) !== 'COMPLETED') {
            return; // Not paid (abandoned or still in progress): nothing to recover.
        }

        $paid = (float) ($details['purchase_units'][0]['payments']['captures'][0]['amount']['value']
            ?? $details['purchase_units'][0]['amount']['value'] ?? 0);

        if ($this->option('dry-run')) {
            $this->warn("DRY RUN: Would recover order {$order->id} (paid £{$paid})");
            return;
        }

        $recovered = DB::transaction(function () use ($order) {
            // Re-read under lock: the customer's capture may have finished meanwhile.
            $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
            if (!$fresh || $fresh->payment_status === 'paid') {
                return false;
            }

            $fresh->update(['payment_status' => 'paid', 'status' => 'completed']);

            if (!$fresh->items()->exists()) {
                $items = [];
                foreach (json_decode($fresh->cart_snapshot ?? '[]', true) ?: [] as $item) {
                    $items[] = [
                        'order_id' => $fresh->id,
                        'product_id' => $item['id'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['price'],
                        'total_price' => $item['price'] * $item['quantity'],
                        'product_options' => !empty($item['options']) ? json_encode($item['options']) : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
                if ($items) {
                    OrderItem::insert($items);
                }
            }

            return true;
        });

        if (!$recovered) {
            return;
        }

        $order->refresh();
        Log::warning('PayPal order recovered by paypal:recover', ['order_id' => $order->id, 'paid' => $paid]);

        if (abs($paid - (float) $order->total_amount) > 0.01) {
            Log::critical('Recovered PayPal order amount mismatch', [
                'order_id' => $order->id, 'paid' => $paid, 'order_total' => $order->total_amount,
            ]);
        }

        try {
            Mail::to($order->customer_email)->send(new CustomerOrderMail($order));
            foreach (self::ADMIN_EMAILS as $admin) {
                Mail::to($admin)->send(new AdminOrderMail($order));
            }
            Mail::raw(
                "Order {$order->order_number} was paid on PayPal (£" . number_format($paid, 2) . ") but had not completed on the website.\n"
                . "It has now been recovered automatically and the customer has been sent their confirmation.\n"
                . ($paid + 0.01 < (float) $order->total_amount ? "WARNING: amount paid is less than the order total (£{$order->total_amount}).\n" : ''),
                fn ($m) => $m->to(self::ADMIN_EMAILS)->subject("PayPal order recovered: {$order->order_number}")
            );
        } catch (\Throwable $e) {
            Log::error('paypal:recover email failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        $this->info("Recovered order {$order->id}");
    }
}
