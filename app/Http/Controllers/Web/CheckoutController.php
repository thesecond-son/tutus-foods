<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\DeliveryOption;
use App\Models\PickupLocation;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Square\SquareClient;
use Square\Environments;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\Types\Money;
use Square\Types\Currency;
use App\Mail\AdminOrderMail;
use App\Mail\CustomerOrderMail;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use App\Models\CheckoutPageSetting;
use App\Models\Product;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    /** Names of cart items dropped by refreshCartFromProducts() as no longer available. */
    private array $unavailableItems = [];

    /**
     * The cart stores a snapshot of product settings taken when the item was
     * added. Re-read them from the database so admin changes (e.g. turning
     * off "pickup only", price changes) apply to carts that already exist.
     */
    private function refreshCartFromProducts($cart): array
    {
        $cart = is_array($cart) ? $cart : [];

        $ids = collect($cart)->pluck('id')->filter()->unique();
        if ($ids->isEmpty()) {
            return $cart;
        }

        $products = Product::whereIn('id', $ids)->get()->keyBy('id');

        foreach ($cart as $key => $item) {
            $product = $products->get($item['id'] ?? null);
            if (!$product || !$product->active) {
                // Deleted or switched off in the admin: it can't be bought.
                $this->unavailableItems[] = $item['name'] ?? 'An item';
                unset($cart[$key]);
                continue;
            }

            $cart[$key] = array_merge($item, [
                'name' => $product->name,
                'slug' => $product->slug,
                'price' => $product->base_price,
                'image' => $product->image_path,
                'pickup_only' => (bool) $product->pickup_only,
                'pre_order' => (bool) $product->pre_order,
                'pre_order_expectation' => $product->pre_order_expectation,
                'weight' => (float) ($product->weight ?? 0),
                'seasonal' => (bool) $product->seasonal,
                'season_start' => $product->season_start,
                'season_end' => $product->season_end,
            ]);
        }

        return $cart;
    }

    private function cartRequiresPickup(array $cart): bool
    {
        return collect($cart)->contains(fn ($item) => !empty($item['pickup_only']));
    }

    /**
     * Server-side enforcement of pickup-only products. Must run BEFORE any
     * payment is taken.
     */
    private function ensureDeliveryTypeAllowed(array $cart, Request $request): void
    {
        if ($request->delivery_type === 'delivery' && $this->cartRequiresPickup($cart)) {
            throw ValidationException::withMessages([
                'delivery_type' => 'Some products in your cart are pickup-only. Please choose pickup.',
            ]);
        }
    }

    /**
     * Everything an order needs, checked BEFORE any payment is created or
     * charged. Anything that fails after money is taken can only be fixed by
     * hand, so nothing here may be left to the post-payment step.
     */
    private function checkoutRules(): array
    {
        return [
            'customer_email'      => 'required|email|max:255',
            'customer_first_name' => 'required|string|max:255',
            'customer_last_name'  => 'required|string|max:255',
            // Email is required (confirmation is sent there); phone is optional.
            'customer_phone'      => 'nullable|string|max:50',
            'customer_instagram'  => 'nullable|string|max:255',
            'order_notes'         => 'nullable|string|max:2000',
            'delivery_type'       => 'required|in:pickup,delivery',
            // Without a delivery option calculateDeliveryFee() returns 0 and the
            // customer is charged for the items only (the Dec 2026 PayPal bug).
            'delivery_option_id'  => 'required_if:delivery_type,delivery|nullable|exists:delivery_options,id',
            'delivery_address'    => 'required_if:delivery_type,delivery|nullable|string|max:500',
            'delivery_town'       => 'required_if:delivery_type,delivery|nullable|string|max:500',
            'delivery_postcode'   => 'required_if:delivery_type,delivery|nullable|string|max:500',
            'pickup_location_id'  => 'required_if:delivery_type,pickup|nullable|exists:pickup_locations,id',
            'pickup_date'         => 'required_if:delivery_type,pickup|nullable|date',
            'pickup_time'         => 'nullable|string|max:50',
        ];
    }

    /**
     * Returns a customer-facing error, or null when the order can be paid for.
     */
    private function checkoutError(array $cart, Request $request): ?string
    {
        // Never charge for a cart that differs from the one the customer saw.
        if (!empty($this->unavailableItems)) {
            return implode(', ', array_unique($this->unavailableItems))
                . ' is no longer available. Please refresh the page to update your cart.';
        }

        if (empty($cart)) {
            return 'Your cart is empty.';
        }

        $validator = \Validator::make($request->all(), $this->checkoutRules(), [
            'delivery_option_id.required_if' => 'Please choose a delivery option.',
            'delivery_address.required_if'   => 'Please enter your delivery address.',
            'delivery_town.required_if'      => 'Please enter your delivery town.',
            'delivery_postcode.required_if'  => 'Please enter your delivery postcode.',
            'pickup_location_id.required_if' => 'Please choose a pickup location.',
            'pickup_date.required_if'        => 'Please choose a pickup date.',
            'customer_email.required'        => 'Please enter your email address.',
            'customer_email.email'           => 'Please enter a valid email address.',
        ]);

        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        if ($request->delivery_type === 'delivery' && $this->cartRequiresPickup($cart)) {
            return 'Some products in your cart are pickup-only. Please choose pickup.';
        }

        // Closed dates set in the admin ("Closed Dates"): no pickups those days.
        if ($request->delivery_type === 'pickup' && ($closed = \App\Models\BlockedDate::pickupBlockedOn($request->pickup_date))) {
            return 'Pickups are not available from ' . $closed->start_date->format('j F') . ' to '
                . $closed->end_date->format('j F') . '. Please choose another pickup date.';
        }

        $cartItems = collect($cart);
        if ($cartItems->contains(fn ($i) => !empty($i['seasonal'])) && $cartItems->contains(fn ($i) => empty($i['seasonal']))) {
            return 'Seasonal items must be ordered separately. Please remove non-seasonal items to continue.';
        }

        return null;
    }

    /** Lets this browser view the success page for an order it just paid for. */
    private function rememberPlacedOrder(Order $order): void
    {
        $ids = session('placed_orders', []);
        $ids[] = $order->id;
        session(['placed_orders' => array_values(array_unique(array_slice($ids, -20)))]);
    }

    public function index()
    {
        $cart = $this->refreshCartFromProducts(session()->get('cart', []));
        session()->put('cart', $cart);

        if ($this->unavailableItems) {
            // Shown at the top of the checkout form; the items are already removed.
            view()->share('errors', (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag([
                implode(', ', array_unique($this->unavailableItems)) . ' is no longer available and has been removed from your cart.',
            ])));
        }

        $deliveryOptions = DeliveryOption::all();
        $pickupLocations = PickupLocation::all();
        $checkoutSettings = CheckoutPageSetting::instance();

        // Closed dates (admin "Closed Dates"): greyed out in the pickup calendar,
        // and a notice on delivery while deliveries are paused.
        $closedPickupRanges = \App\Models\BlockedDate::upcoming()
            ->where('blocks_pickup', true)
            ->map(fn ($b) => ['from' => $b->start_date->toDateString(), 'to' => $b->end_date->toDateString()])
            ->values();
        $deliveryPause = \App\Models\BlockedDate::deliveryPausedNow();

        return view('web.checkout.index', compact('checkoutSettings','cart', 'deliveryOptions', 'pickupLocations', 'closedPickupRanges', 'deliveryPause'));
    }

    // --- Order creation after payment ---
    private function createOrderAfterPayment(Request $request, array $cart, $paymentMethod, $paymentStatus, $paymentReference = null)
    {
        // $cart is exactly the cart that was charged: never re-read it from the
        // request here, or the stored items/total could differ from the charge.
        if (!$cart) {
            // A payment has already been captured at this point — never quietly return
            // a JsonResponse here, since callers expect an Order and will crash on ->id,
            // silently masking a successful charge as a "failed" response.
            throw new \Exception(
                "Cart was empty when finalizing a paid order (payment_reference: {$paymentReference}). " .
                "Payment succeeded but no order could be created — needs manual reconciliation."
            );
        }

        // No validation here: the request was fully checked by checkoutError()
        // before charging. Throwing now would leave a paid order unrecorded.
        $totalAmount = $this->calculateTotal($cart, $request);

        $order = DB::transaction(function () use (
            $request,
            $cart,
            $totalAmount,
            $paymentMethod,
            $paymentStatus,
            $paymentReference
        ) {
            $order = Order::create([
                'order_number' => 'ORD-' . strtoupper(uniqid()),
                'customer_email' => $request->customer_email,
                'customer_first_name' => $request->customer_first_name,
                'customer_last_name' => $request->customer_last_name,
                'customer_phone' => $request->customer_phone,
                'customer_instagram' => $request->customer_instagram,
                'order_notes' => $request->order_notes,
                'delivery_type' => $request->delivery_type,
                'delivery_option_id' => $request->delivery_option_id,
                'delivery_address' => $request->delivery_address,
                'delivery_town' => $request->delivery_town,
                'delivery_postcode' => $request->delivery_postcode,
                'delivery_fee' => $this->calculateDeliveryFee($cart, $request),
                'pickup_location_id' => $request->pickup_location_id,
                'pickup_date' => $request->pickup_date,
                'pickup_time' => $request->pickup_time,
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'status'              => 'completed',
                'payment_reference' => $paymentReference,
                'delivery_pickup_status' => false,
            ]);
    
            // Prepare multiple order items
            $orderItems = [];
            foreach ($cart as $details) {
                $orderItems[] = [
                    'order_id' => $order->id,
                    'product_id' => $details['id'], // ✅ REAL ID
                    'quantity' => $details['quantity'],
                    'unit_price' => $details['price'],
                    'total_price' => $details['price'] * $details['quantity'],
                    'product_options' => !empty($details['options'])
                        ? json_encode($details['options'])
                        : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            OrderItem::insert($orderItems);
            \Log::info('Items Ordered', ['Order Items' => $orderItems]);
    
            // Clear cart
            session()->forget('cart');

            return $order;
        });

        $this->rememberPlacedOrder($order);

        // REGISTER EMAILS HERE (inside transaction)
        DB::afterCommit(function () use ($order) {
            try {
                Mail::to($order->customer_email)->send(new CustomerOrderMail($order));
                Mail::to('info@tutuscupcakes.com')->send(new AdminOrderMail($order));
                Mail::to('rominiyifatinikun@gmail.com')->send(new AdminOrderMail($order));
            } catch (\Throwable $e) {
                // ✅ A broken mail provider must never mask a successful payment.
                \Log::error('Order confirmation email failed', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });

    return $order;
}


// --- PayPal ---
public function createPayPalOrder(Request $request)
{
    $cart = $this->refreshCartFromProducts(session()->get('cart') ?: $request->cart);

    // Check everything before creating anything at PayPal, so a bad request
    // never leaves an orphan PayPal order (or an under-priced one) behind.
    if ($error = $this->checkoutError($cart, $request)) {
        return response()->json(['error' => true, 'message' => $error], 422);
    }

    try {

        // ✅ Actually calculate from cart server-side (the comment already said
        // this was the intent — $request->total was being trusted directly,
        // which let the client set the entire PayPal order amount).
        $total = $this->calculateTotal($cart, $request);

        \Log::info('Creating PayPal Order', [
            'cart' => $cart,
            'total' => $total
        ]);        

        // Temporary log
        if ($total <= 0) {
            return response()->json([
                'error' => true,
                'message' => 'Total must be greater than zero.',
            ], 422);
        }

        $provider = app(PayPalClient::class);
        $provider->setApiCredentials(config('paypal'));

        // 1. Generate Access Token
        $accessToken = $provider->getAccessToken();

        if (!$accessToken) {
            \Log::error('PayPal access token failed');
            return response()->json([
                'error' => true,
                'message' => 'Could not get PayPal access token',
            ], 500);
        }

        // 2. Create actual ORDER
        $order = $provider->createOrder([
            "intent" => "CAPTURE",
            "purchase_units" => [[
                "amount" => [
                    "currency_code" => "GBP",
                    "value" => $total
                ]
            ]]
        ]);

        \Log::info('PayPal raw response', ['order' => $order]);

         // Check for errors from PayPal
         if (!isset($order['id'])) {
            \Log::error('PayPal Order creation failed', ['response' => $order]);
            return response()->json([
                'error' => true,
                'message' => $order['message'] ?? 'PayPal order creation failed',
                'paypal' => $order,
            ], 500);
        }

        \Log::info('PayPal Order Creation Response', $order);

        $localOrder = Order::create([
            'order_number'      => 'ORD-' . strtoupper(uniqid()),
            'paypal_order_id'   => $order['id'],
            'payment_reference' => $order['id'],
        
            'customer_email'    => $request->customer_email,
            'customer_first_name' => $request->customer_first_name,
            'customer_last_name'  => $request->customer_last_name,
            'customer_phone'    => $request->customer_phone,
            'customer_instagram'=> $request->customer_instagram,
            'order_notes'       => $request->order_notes,

            'delivery_type'     => $request->delivery_type,
            'delivery_option_id'=> $request->delivery_option_id,
            'delivery_address'  => $request->delivery_address,
            'delivery_town'     => $request->delivery_town,
            'delivery_postcode' => $request->delivery_postcode,
            'delivery_fee'      => $this->calculateDeliveryFee($cart, $request),
        
            'pickup_location_id'=> $request->pickup_location_id,
            'pickup_date'       => $request->pickup_date,
            'pickup_time'       => $request->pickup_time,

            'cart_snapshot'     => json_encode($cart),
        
            'total_amount'      => $total,
            'payment_method'    => 'paypal',
            'payment_status'    => 'pending',
            'status'            => 'pending',
        ]);        
        
        \Log::info('Local Order Created', ['order' => $localOrder->toArray()]);
        \Log::info('Saved Order Fields', $localOrder->toArray());


        // SUCCESS — return the PayPal order ID
        return response()->json([
            'orderID' => $order['id'] ?? null
        ]);

    } catch (\Exception $e) {

        \Log::error('PayPal Order Error', [
            'message' => $e->getMessage(),
        ]);

        return response()->json([
            'error'   => true,
            'message' => 'Could not create PayPal order.',
            'details' => $e->getMessage(),
        ], 500);
    }
}    
    

public function capturePayPalOrder(Request $request)
{
    \Log::info('Incoming PayPal capture request', $request->all());

    if (! $request->expectsJson()) {
        return response()->json(['error' => 'Invalid request'], 422);
    }

    $orderID = $request->input('order_id');

    // 1️⃣ Find local order FIRST using the PayPal order ID
    $order = Order::where('paypal_order_id', $orderID)->first();

    if (! $order) {
        \Log::error('PayPal capture but local order not found', [
            'paypal_order_id' => $orderID,
        ]);

        return response()->json([
            'error' => 'Order not found',
        ], 404);
    }

    // 2️⃣ Prevent double capture / double restore
    if ($order->payment_status === 'paid') {
        return response()->json([
            'status' => 'success',
            'order_id' => $order->id,
        ]);
    }
    
    // Pickup-only check against the snapshot, before any money is captured
    $snapshotCart = json_decode($order->cart_snapshot ?? '[]', true) ?: [];
    if ($order->delivery_type === 'delivery' && $this->cartRequiresPickup($snapshotCart)) {
        return response()->json([
            'status' => 'failed',
            'message' => 'Some products in your cart are pickup-only. Please choose pickup.',
        ], 422);
    }

    // 3️⃣ Capture payment from PayPal
    $provider = app(PayPalClient::class);
    $provider->setApiCredentials(config('paypal'));
    $provider->getAccessToken();


    // Log for debugging
    \Log::info('PayPal Order Captured', ['order_id' => $orderID]);

    $result = $provider->capturePaymentOrder($orderID);

    \Log::info('PayPal Capture Result', ['result' => $result]);
    \Log::info('Capture Request Data', $request->all());
    \Log::info('PayPal Order ID', ['order_id' => $orderID]);


    // 4️⃣ Handle success
    if (($result['status'] ?? null) === 'COMPLETED') {

        DB::transaction(function () use ($order, $request) {

            // 1️⃣ Mark order as paid. Delivery/pickup details and the fee were
            // fixed when the PayPal order (and its amount) was created, so they
            // are NOT taken from this request: changing them here would let the
            // stored order disagree with what was actually charged.
            $order->update([
                'payment_status' => 'paid',
                'status' => 'completed',
                'customer_instagram' => $request->customer_instagram ?? $order->customer_instagram,
                'order_notes'        => $request->order_notes ?? $order->order_notes,
            ]);

            if ($order->items()->exists()) {
                return;
            }
    
            // 2️⃣ Restore items from snapshot
            $cart = json_decode($order->cart_snapshot, true);

            if (!is_array($cart) || empty($cart)) {
                throw new \Exception('Invalid cart snapshot for order ' . $order->id);
            }

    
            $items = [];
    
            foreach ($cart as $item) {
                $items[] = [
                    'order_id' => $order->id,
                    'product_id' => $item['id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['price'],
                    'total_price' => $item['price'] * $item['quantity'],
                    'product_options' => !empty($item['options'])
                        ? json_encode($item['options'])
                        : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
    
            OrderItem::insert($items);
    
            \Log::info('Order restored from PayPal capture', [
                'order_id' => $order->id,
                'items' => count($items),
            ]);
        });
    
        DB::afterCommit(function () use ($order) {
            try {
                Mail::to($order->customer_email)->send(new CustomerOrderMail($order));
                Mail::to('info@tutuscupcakes.com')->send(new AdminOrderMail($order));
                Mail::to('rominiyifatinikun@gmail.com')->send(new AdminOrderMail($order));
            } catch (\Throwable $e) {
                \Log::error('Order confirmation email failed', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });

        session()->forget('cart');
        $this->rememberPlacedOrder($order);

        return response()->json([
            'status' => 'success',
            'order_id' => $order->id,
            'redirect' => route('checkout.success', ['order' => $order->id])
        ]);

        
    }    

    // 5️⃣ Capture failed
    return response()->json([
        'status' => 'failed',
        'message' => 'Payment not completed',
    ], 400);
}


public function getSquareConfig()
{
    $mode = config('services.square.mode', 'sandbox');

    $appId = $mode === 'live'
        ? config('services.square.live_application_id')
        : config('services.square.sandbox_application_id');

    $locationId = $mode === 'live'
        ? config('services.square.live_location_id')
        : config('services.square.sandbox_location_id');

    return response()->json([
        'appId' => $appId,
        'locationId' => $locationId,
    ]);
}


public function createSquarePayment(Request $request)
{
    \Log::info('Square payment initiated', [
        'payment_method' => 'square',
        'session_id' => session()->getId(),
    ]);

    // The session cart is the source of truth; the request copy is only a
    // fallback for a session lost during 3DS. Prices always come from the DB.
    // This same $cart is charged AND recorded, so they can never differ.
    $cart = $this->refreshCartFromProducts(session()->get('cart') ?: $request->input('cart'));

    if ($error = $this->checkoutError($cart, $request)) {
        return response()->json(['status' => 'failed', 'errors' => $error], 422);
    }

    if (!$request->filled('source_id')) {
        return response()->json(['status' => 'failed', 'errors' => 'Card details are missing. Please try again.'], 422);
    }

    $totalAmount = $this->calculateTotal($cart, $request);

    if ($totalAmount <= 0) {
        return response()->json(['status' => 'failed', 'errors' => 'Invalid total'], 400);
    }

    $mode = config('services.square.mode', 'sandbox');

    $accessToken = $mode === 'live'
        ? config('services.square.live_access_token')
        : config('services.square.sandbox_access_token');

    \Log::info('Square Backend Mode Check', [
        'mode' => $mode,
        'token_prefix' => substr($accessToken, 0, 4),
    ]);
        

    // Bound in tests to fake Square; otherwise the real SDK client.
    $square = app()->bound('square.client')
        ? app('square.client')
        : new SquareClient(
            token: $accessToken,
            options: [
                'baseUrl' => $mode === 'live'
                    ? Environments::Production->value
                    : Environments::Sandbox->value,
            ]
        );

    $orderId = 'ORD-' . strtoupper(uniqid());

    // A card token can only be charged once; keying idempotency on it means a
    // retried request (double click, network retry) can't charge twice.
    $idempotencyKey = 'sq-' . substr(hash('sha256', (string) $request->source_id), 0, 40);

    // ✅ Correct Money object
    $money = new Money([
        'amount' => (int) round($totalAmount * 100), // smallest unit
        'currency' => 'GBP',
    ]);

    // ✅ Correct CreatePaymentRequest
    $paymentRequest = new CreatePaymentRequest([
        'sourceId' => (string) $request->source_id,
        'idempotencyKey' => $idempotencyKey,
        'amountMoney' => $money,
        'autocomplete' => true,
        'buyerEmailAddress' => $request->customer_email,
        'verificationToken' => $request->verification_token,
        'note' => "Order $orderId",
    ]);

    try {
        // ✅ CORRECT METHOD
        $response = $square->payments->create(
            request: $paymentRequest
        );

         // The response is the result directly, not wrapped
         \Log::info('Square Payment Response', ['response' => $response]);

         $payment = $response->getPayment();

        // Check if payment was successful
        
        if ($payment && $payment->getStatus() === 'COMPLETED') {
 
            try {
                $order = $this->createOrderAfterPayment(
                    $request,
                    $cart,
                    'square',
                    'paid',
                    $payment->getId()
                );
 
                return response()->json([
                    'status' => 'success',
                    'order_id' => $order->id,
                    'payment_id' => $payment->getId(),
                ]);
 
            } catch (\Throwable $e) {
                // ✅ Money has already been captured by Square at this point.
                // Never tell the customer "failed" here — that invites a retry and a double charge.
                \Log::critical('Order creation failed AFTER successful Square payment', [
                    'payment_id' => $payment->getId(),
                    'amount' => $payment->getAmountMoney()?->getAmount(),
                    'buyer_email' => $request->customer_email,
                    'error' => $e->getMessage(),
                ]);
 
                try {
                    Mail::raw(
                        "URGENT: Square payment {$payment->getId()} for £" .
                        number_format(($payment->getAmountMoney()?->getAmount() ?? 0) / 100, 2) .
                        " succeeded but no order was created.\n" .
                        "Customer: {$request->customer_email}\n" .
                        "Error: {$e->getMessage()}\n" .
                        "Please reconcile manually in the Square dashboard.",
                        function ($message) {
                            $message->to('info@tutuscupcakes.com')
                                    ->to('rominiyifatinikun@gmail.com')
                                    ->subject('⚠️ Manual reconciliation needed — paid order not recorded');
                        }
                    );
                } catch (\Throwable $mailError) {
                    \Log::critical('Failed to send urgent reconciliation alert', [
                        'error' => $mailError->getMessage(),
                    ]);
                }
 
                return response()->json([
                    'status' => 'success',
                    'payment_id' => $payment->getId(),
                    'note' => 'Payment received. Your order is being finalized — you will receive a confirmation shortly.',
                ]);
            }
        }

        \Log::error('Square Payment Failed', ['response' => $response]);

        return response()->json([
            'status' => 'failed',
            'errors' => $response['errors'] ?? ['message' => 'Payment not completed'],
        ], 400);

        } catch (\Throwable $e) {
            \Log::error('Square Exception', ['error' => $e->getMessage()]);
            return response()->json(['status' => 'failed', 'errors' => $e->getMessage()], 500);
        }
    }


    // --- Total calculation ---
    private function calculateTotal($cart, $request)
    {
        $subtotal = 0;
        foreach ($cart as $item) {
            $subtotal += $item['price'] * $item['quantity'];
        }

        return $subtotal + $this->calculateDeliveryFee($cart, $request);
    }

    /**
     * Server-side source of truth for the delivery fee — never trust
     * $request->delivery_fee for the actual charge or the stored order
     * record, since that's client-supplied and can drift from what the
     * delivery option/weight ranges actually resolve to.
     */
    private function calculateDeliveryFee($cart, $request)
    {
        if ($request->delivery_type !== 'delivery' || !$request->delivery_option_id) {
            return 0;
        }

        $option = DeliveryOption::find($request->delivery_option_id);
        if (!$option) {
            return 0;
        }

        if ($option->calculated_by === 'flat_rate') {
            return (float) $option->rate;
        }

        if ($option->calculated_by === 'weight_based') {
            $totalWeight = array_sum(array_map(fn($item) => $item['weight'] * $item['quantity'], $cart));
            $range = $option->weightRanges()
                ->where('min_weight', '<=', $totalWeight)
                ->where('max_weight', '>=', $totalWeight)
                ->first();

            if ($range) {
                return (float) $range->rate;
            }

            // ✅ No weight range matched — fall back to the delivery option's
            // own configured default rate (documented in the admin form as
            // "Default charge applied if no weight range matches"), instead
            // of silently charging £0 delivery.
            \Log::warning('No weight range matched for delivery fee — using default rate', [
                'delivery_option_id' => $option->id,
                'total_weight' => $totalWeight,
                'default_rate' => $option->rate,
            ]);

            return (float) $option->rate;
        }

        return 0;
    }

    /**
     * The checkout form's plain POST target. Orders are only ever created
     * after a real Square or PayPal payment, so this never creates one: it
     * used to store unpaid "pending" orders and email them out as if placed.
     */
    public function store(Request $request)
    {
        return redirect()->route('checkout')
            ->withErrors('Please complete your order by paying with card or PayPal below.');
    }

    public function success($orderId)
    {
        // Only the browser that placed the order may see its details (name,
        // phone, address). Order ids are sequential, so without this check
        // anyone could read every customer's details by changing the number.
        if (!in_array((int) $orderId, array_map('intval', session('placed_orders', [])), true)) {
            return redirect()->route('home')
                ->with('status', 'Thank you for your order. Your confirmation has been sent by email.');
        }

        $order = Order::with(['items.product'])->findOrFail($orderId);

        session()->forget('cart');

        return view('web.checkout.success', compact('order'));
    }
}
