<?php

namespace App\Console\Commands;

use App\Models\DeliveryOption;
use App\Models\NewsletterSubscriber;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PageView;
use App\Models\PickupLocation;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Turns a copy of the production database into a safe demo site:
 * removes real customer data and staff logins, adds made-up orders,
 * visits and subscribers, and creates one admin login.
 *
 * Refuses to run unless APP_ENV is staging (or local), payments are in
 * sandbox mode and email is not actually sent.
 */
class PrepareStaging extends Command
{
    protected $signature = 'staging:prepare
        {--admin-email= : Email for the admin login (required)}
        {--admin-name=Demo Admin : Name shown in the admin panel}
        {--password= : Admin password (a random one is generated and shown if left out)}
        {--orders=45 : How many demo orders to create}
        {--days=60 : Spread demo orders and visits over this many past days}
        {--force : Skip the confirmation question}';

    protected $description = 'Wipe real customer data on staging and fill it with demo orders, visits and an admin login';

    private const FIRST = ['Amara', 'James', 'Chloe', 'Tunde', 'Sophie', 'Daniel', 'Priya', 'Oliver', 'Ngozi', 'Emily', 'Marcus', 'Hannah', 'Kemi', 'Lucy', 'Ryan', 'Zara', 'Ben', 'Aisha', 'Tom', 'Grace'];

    private const LAST = ['Okafor', 'Smith', 'Brown', 'Adeyemi', 'Taylor', 'Patel', 'Wilson', 'Evans', 'Mensah', 'Clarke', 'Hughes', 'Walker', 'Bello', 'Green', 'Khan', 'Wright'];

    private const TOWNS = [['Bristol', 'BS1 4DJ'], ['Bath', 'BA1 1LT'], ['Keynsham', 'BS31 1HS'], ['Clevedon', 'BS21 7RH'], ['Portishead', 'BS20 7HG']];

    private const NOTES = [null, null, null, 'Happy birthday Mum! please', 'Nut-free if possible', 'Please write "Congrats Sam"', 'Leave with neighbour at no. 12', null];

    public function handle(): int
    {
        if (! app()->environment(['staging', 'local'])) {
            $this->error('Refusing to run: APP_ENV is "'.app()->environment().'". This command only runs on staging (or local).');

            return self::FAILURE;
        }
        if (config('services.square.mode') === 'live' || config('services.paypal.mode') === 'live') {
            $this->error('Refusing to run: SQUARE_MODE or PAYPAL_MODE is "live". Staging must use sandbox payments.');

            return self::FAILURE;
        }
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->error('Refusing to run: MAIL_MAILER is "'.config('mail.default').'". Set MAIL_MAILER=log on staging so demo orders never email anyone.');

            return self::FAILURE;
        }

        $email = $this->option('admin-email');
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Pass a valid --admin-email=you@example.com');

            return self::FAILURE;
        }

        $products = Product::where('active', true)->where('base_price', '>', 0)->get();
        if ($products->isEmpty()) {
            $this->error('No active products found. Import the production database (catalog) first, then run this again.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('This deletes ALL orders, users, subscribers, comments, corporate requests and visit stats in "'.DB::getDatabaseName().'". Continue?')) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($products) {
            $this->scrub();
            $this->seedOrders($products);
            $this->seedVisits($products);
            $this->seedSubscribers();
        });

        $password = $this->option('password') ?: Str::password(16, symbols: false);
        $this->createAdmin($email, $password);

        $this->newLine();
        $this->info('Staging is ready.');
        $this->table(['Admin login', ''], [
            ['URL', rtrim(config('app.url'), '/').'/dashboard'],
            ['Email', $email],
            ['Password', $this->option('password') ? '(the one you passed)' : $password],
        ]);
        if (! $this->option('password')) {
            $this->warn('Copy the password now: it is not stored anywhere else.');
        }

        return self::SUCCESS;
    }

    /** Remove everything that belongs to real people. */
    private function scrub(): void
    {
        OrderItem::query()->delete();
        Order::query()->delete();
        NewsletterSubscriber::query()->delete();
        PageView::query()->delete();
        DB::table('corporate_requests')->delete();
        DB::table('blog_comments')->delete();
        DB::table('model_has_roles')->where('model_type', User::class)->delete();
        DB::table('model_has_permissions')->where('model_type', User::class)->delete();
        if (DB::getSchemaBuilder()->hasTable('sessions')) {
            DB::table('sessions')->delete();
        }
        DB::table('password_reset_tokens')->delete();
        User::query()->delete();
        $this->line('Removed real orders, customers, staff logins and visit stats.');
    }

    private function seedOrders($products): void
    {
        $count = (int) $this->option('orders');
        $days = max(1, (int) $this->option('days'));
        $deliveryOptions = DeliveryOption::all();
        $pickups = PickupLocation::all();

        // A pool smaller than the order count, so some customers order more than once.
        $customers = [];
        for ($c = 0; $c < max(1, (int) ceil($count * 0.7)); $c++) {
            $customers[] = [Arr::random(self::FIRST), Arr::random(self::LAST), random_int(1, 99)];
        }

        for ($i = 0; $i < $count; $i++) {
            [$first, $last, $n] = Arr::random($customers);
            // Most orders recent-ish, a few in the next days as upcoming pickups.
            $placed = Carbon::now()->subDays(random_int(0, $days))->setTime(random_int(8, 21), random_int(0, 59));
            $method = random_int(1, 100) <= 70 ? 'square' : 'paypal';

            // Mostly successful; a couple of failed / abandoned ones to show those states.
            $roll = random_int(1, 100);
            [$paymentStatus, $status] = $roll <= 88 ? ['paid', 'completed'] : ($roll <= 94 ? ['pending', 'pending'] : ['failed', 'failed']);

            $isDelivery = $deliveryOptions->isNotEmpty() && (random_int(0, 1) === 1 || $pickups->isEmpty());

            $lines = $products->random(min($products->count(), random_int(1, 3)));
            $items = [];
            $subtotal = 0;
            foreach ($lines as $p) {
                $qty = random_int(1, 3);
                $price = (float) $p->base_price;
                $subtotal += $price * $qty;
                $items[] = ['product' => $p, 'qty' => $qty, 'price' => $price];
            }

            $fee = 0;
            $data = [
                'order_number' => 'ORD-DEMO'.strtoupper(Str::random(8)),
                'payment_reference' => 'DEMO-'.strtoupper(Str::random(10)),
                'customer_email' => strtolower($first.'.'.$last.$n).'@example.com',
                'customer_first_name' => $first,
                'customer_last_name' => $last,
                'customer_phone' => '07700 900'.str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT),
                'customer_instagram' => random_int(0, 3) === 0 ? '@'.strtolower($first).'bakes' : null,
                'order_notes' => Arr::random(self::NOTES),
                'payment_method' => $method,
                'payment_status' => $paymentStatus,
                'status' => $status,
                'delivery_pickup_status' => $status === 'completed' && $placed->lt(now()->subDays(3)),
            ];

            if ($isDelivery) {
                $opt = $deliveryOptions->random();
                $fee = (float) ($opt->rate ?? 0);
                [$town, $postcode] = Arr::random(self::TOWNS);
                $data += [
                    'delivery_type' => 'delivery',
                    'delivery_option_id' => $opt->id,
                    'delivery_address' => random_int(1, 120).' '.Arr::random(['High Street', 'Church Road', 'Park Avenue', 'Station Road', 'Mill Lane']),
                    'delivery_town' => $town,
                    'delivery_postcode' => $postcode,
                ];
            } else {
                $loc = $pickups->random();
                $data += [
                    'delivery_type' => 'pickup',
                    'pickup_location_id' => $loc->id,
                    'pickup_date' => $placed->copy()->addDays(random_int(2, 6))->toDateString(),
                    'pickup_time' => Arr::random(['10:00', '11:30', '13:00', '15:30', '17:00']),
                ];
            }

            $data['delivery_fee'] = $fee;
            $data['total_amount'] = round($subtotal + $fee, 2);

            $order = new Order($data);
            $order->created_at = $placed;
            $order->updated_at = $placed;
            $order->save();

            foreach ($items as $it) {
                OrderItem::insert([
                    'order_id' => $order->id,
                    'product_id' => $it['product']->id,
                    'quantity' => $it['qty'],
                    'unit_price' => $it['price'],
                    'total_price' => $it['price'] * $it['qty'],
                    'product_options' => null,
                    'created_at' => $placed,
                    'updated_at' => $placed,
                ]);
            }
        }
        $this->line("Created {$count} demo orders.");
    }

    /** Fake visit stats so the Analytics page has something to show. */
    private function seedVisits($products): void
    {
        $days = max(1, (int) $this->option('days'));
        $sources = ['Direct' => 30, 'Google' => 25, 'Instagram' => 25, 'Facebook' => 8, 'TikTok' => 6, 'WhatsApp' => 6];
        $funnel = ['home' => '/', 'shop' => '/products', 'product' => '/products', 'cart' => '/cart', 'checkout' => '/checkout', 'order_confirmed' => '/checkout/success'];
        $rows = [];

        for ($d = $days; $d >= 0; $d--) {
            $visitors = random_int(15, 45);
            for ($v = 0; $v < $visitors; $v++) {
                $hash = hash('sha256', Str::random(20));
                $source = $this->weighted($sources);
                $at = Carbon::now()->subDays($d)->setTime(random_int(7, 22), random_int(0, 59));
                foreach ($funnel as $type => $path) {
                    $subject = null;
                    if ($type === 'product') {
                        $p = $products->random();
                        $subject = $p->slug;
                        $path = '/products?product='.$p->slug;
                    }
                    $rows[] = ['page_type' => $type, 'path' => $path, 'subject' => $subject, 'visitor_hash' => $hash, 'source' => $type === 'home' ? $source : 'Internal', 'created_at' => $at->copy()];
                    $at->addMinutes(random_int(1, 4));
                    // Drop-off at each step, like a real shop.
                    if (random_int(1, 100) > (['home' => 70, 'shop' => 75, 'product' => 35, 'cart' => 60, 'checkout' => 70][$type] ?? 0)) {
                        break;
                    }
                }
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            PageView::insert($chunk);
        }
        $this->line('Created '.count($rows).' demo page visits.');
    }

    private function seedSubscribers(): void
    {
        for ($i = 0; $i < 25; $i++) {
            NewsletterSubscriber::firstOrCreate(
                ['email' => strtolower(Arr::random(self::FIRST).'.'.Arr::random(self::LAST).$i).'@example.com'],
                ['subscribed' => true]
            );
        }
    }

    private function createAdmin(string $email, string $password): void
    {
        $user = User::create(['name' => $this->option('admin-name'), 'email' => $email, 'password' => Hash::make($password)]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $role->syncPermissions(Permission::pluck('name')->toArray());
        $user->assignRole($role);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function weighted(array $weights): string
    {
        $r = random_int(1, array_sum($weights));
        foreach ($weights as $k => $w) {
            if (($r -= $w) <= 0) {
                return $k;
            }
        }

        return array_key_first($weights);
    }
}
