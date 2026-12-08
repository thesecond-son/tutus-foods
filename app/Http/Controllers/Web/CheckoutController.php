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
            if (!$product) {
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
     * A delivery order must name a real delivery option, otherwise
     * calculateDeliveryFee() returns 0 and the customer is charged for the
     * items only. Must run BEFORE any payment is created or charged.
     */
    private function deliveryOptionError(Request $request): ?string
    {
        if ($request->delivery_type !== 'delivery') {
            return null;
        }

        if (!$request->delivery_option_id || !DeliveryOption::whereKey($request->delivery_option_id)->exists()) {
            return 'Please choose a delivery option.';
        }

        return null;
    }

    public function index()
    {
        $cart = $this->refreshCartFromProducts(session()->get('cart', []));
        session()->put('cart', $cart);

        $deliveryOptions = DeliveryOption::all();
        $pickupLocations = PickupLocation::all();
        $checkoutSettings = CheckoutPageSetting::instance();

        return view('web.checkout.index', compact('checkoutSettings','cart', 'deliveryOptions', 'pickupLocations'));
    }

    // --- Order creation after payment ---
    public function createOrderAfterPayment(Request $request, $paymentMethod, $paymentStatus, $paymentReference = null)
    {
        // ✅ Prefer the cart sent with the request (survives session loss during 3DS/redirect flows)
        $cart = $this->refreshCartFromProducts($request->input('cart') ?: session()->get('cart', []));
        if (!$cart) {
            // A payment has already been captured at this point — never quietly return
            // a JsonResponse here, since callers expect an Order and will crash on ->id,
            // silently masking a successful charge as a "failed" response.
            throw new \Exception(
                "Cart was empty when finalizing a paid order (payment_reference: {$paymentReference}). " .
                "Payment succeeded but no order could be created — needs manual reconciliation."
            );
        }

        $request->validate([
            'customer_email' => 'required|email',
            'customer_first_name' => 'required|string',
            'customer_last_name' => 'required|string',
            'customer_phone' => 'required|string',
            'delivery_type' => 'required|in:pickup,delivery',
            'delivery_option_id' => 'nullable|exists:delivery_options,id',
            'delivery_address' => 'nullable|string|max:500',
            'delivery_town' => 'nullable|string|max:500',
            'delivery_postcode' => 'nullable|string|max:500',
            'delivery_fee' => 'nullable|numeric|min:0',
            'pickup_location_id' => 'nullable|exists:pickup_locations,id',
            'pickup_date' => 'nullable|date',
            'pickup_time' => 'nullable|string',
        ]);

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
    $cart = $this->refreshCartFromProducts($request->cart ?? session()->get('cart'));

    if (!$cart || empty($cart)) {
        return response()->json([
            'error' => true,
            'message' => 'Cart is empty',
        ], 422);
    }

    if ($request->delivery_type === 'delivery' && $this->cartRequiresPickup($cart)) {
        return response()->json([
            'error' => true,
            'message' => 'Some products in your cart are pickup-only. Please choose pickup.',
        ], 422);
    }

    if ($error = $this->deliveryOptionError($request)) {
        return response()->json(['error' => true, 'message' => $error], 422);
    }

    // Validate before creating anything at PayPal, so a bad request never
    // leaves an orphan PayPal order behind.
    $request->validate([
        'customer_email' => 'required|email',
        'customer_first_name' => 'required|string',
        'customer_last_name' => 'required|string',
        'delivery_type' => 'required|in:pickup,delivery',
    ]);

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

    $cart = $this->refreshCartFromProducts(session()->get('cart', []));

    if ($request->delivery_type === 'delivery' && $this->cartRequiresPickup($cart)) {
        return response()->json([
            'status' => 'failed',
            'errors' => 'Some products in your cart are pickup-only. Please choose pickup.',
        ], 422);
    }

    if ($error = $this->deliveryOptionError($request)) {
        return response()->json(['status' => 'failed', 'errors' => $error], 422);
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
        

    // ✅ NEW SDK CLIENT
    $square = new SquareClient(
        token: $accessToken,
        options: [
            'baseUrl' => $mode === 'live'
                ? Environments::Production->value
                : Environments::Sandbox->value,
        ]
    );

    $orderId = 'ORD-' . strtoupper(uniqid());

    // ✅ Correct Money object
    $money = new Money([
        'amount' => (int) round($totalAmount * 100), // smallest unit
        'currency' => 'GBP',
    ]);

    // ✅ Correct CreatePaymentRequest
    $paymentRequest = new CreatePaymentRequest([
        'sourceId' => (string) $request->source_id,
        'idempotencyKey' => (string) $orderId,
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

    public function store(Request $request)
{
    $cart = $this->refreshCartFromProducts(session()->get('cart', []));
    if (empty($cart)) {
        return redirect()->back()->withErrors('Your cart is empty.');
    }

    $this->ensureDeliveryTypeAllowed($cart, $request);

    $request->validate([
        'customer_email' => 'required|email',
        'customer_first_name' => 'required|string',
        'customer_last_name' => 'required|string',
        'customer_phone' => 'required|string',
        'delivery_type' => 'required|in:pickup,delivery',
        'delivery_option_id' => 'nullable|exists:delivery_options,id',
        'delivery_address' => 'nullable|string|max:500',
        'delivery_town' => 'nullable|string|max:500',
        'delivery_postcode' => 'nullable|string|max:500',
        'delivery_fee' => 'nullable|numeric|min:0',
        'pickup_location_id' => 'nullable|exists:pickup_locations,id',
        'pickup_date' => 'nullable|date',
        'pickup_time' => 'nullable|string',
        'payment_method' => 'required|string',
    ]);

    $totalAmount = $this->calculateTotal($cart, $request);

    $order = DB::transaction(function () use ($request, $cart, $totalAmount) {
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
            'payment_method' => $request->payment_method,
            'payment_status' => 'pending', // For now
            'delivery_pickup_status' => false,
        ]);

        $orderItems = [];
        foreach ($cart as $key => $details) {
            $orderItems[] = [
                'order_id' => $order->id,
                'product_id' => $details['id'] ?? $key, 
                'quantity' => $details['quantity'],
                'unit_price' => $details['price'],
                'total_price' => $details['price'] * $details['quantity'],
                'product_options' => !empty($details['options']) ? $details['options'] : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        OrderItem::insert($orderItems);

        session()->forget('cart');

        return $order;
    });


    DB::afterCommit(function () use ($order) {
        Mail::to($order->customer_email)->send(new CustomerOrderMail($order));
        Mail::to('info@tutuscupcakes.com')->send(new AdminOrderMail($order));
        Mail::to('rominiyifatinikun@gmail.com')->send(new AdminOrderMail($order));
    });
    
    // 🔔 3. Create a Filament admin notification
    Notification::make()
        ->title('New Order')
        ->body("Order {$order->order_number} was placed.")
        ->success()
        ->sendToDatabase(\App\Models\User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->get());


    // Redirect to a success page or show a thank-you message
    return redirect()->route('checkout.success', $order->id)->with('status', 'Order placed successfully!');
}


public function success($orderId)
{

    $order = Order::with(['items.product'])->findOrFail($orderId); // load products

    // optional: clear cart session
    session()->forget('cart');

    return view('web.checkout.success', compact('order'));
}


}