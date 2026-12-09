<?php

namespace App\Http\Middleware;

use App\Models\PageView;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Counts storefront page views for the admin Analytics page.
 *
 * Cookie-free and anonymous: the visitor hash mixes the day, IP and browser with
 * the app key, so it changes daily and the IP is never stored. Bots, staff who are
 * logged in, the admin panel and background (JSON/AJAX) requests are not counted.
 * The row is written after the response has been sent, so pages don't wait for it.
 */
class TrackPageView
{
    /** route name => page type */
    public const ROUTES = [
        'home' => 'home',
        'products.index' => 'shop',
        'products.category' => 'shop',
        'shop-christmas' => 'christmas',
        'products.show' => 'product',
        'cart.index' => 'cart',
        'checkout' => 'checkout',
        'checkout.success' => 'order_confirmed',
        'blog.index' => 'blog',
        'blog.category' => 'blog',
        'blog.show' => 'blog_post',
        'about' => 'about',
        'contact' => 'contact',
        'corporate.index' => 'corporate',
        'privacy-policy' => 'other',
        'refund-policy' => 'other',
    ];

    protected const BOTS = '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|curl|wget|python|java\/|go-http|headless|lighthouse|pingdom|uptime|monitor|scrapy|ahrefs|semrush|mj12|dataprovider|httpclient|okhttp|axios|node-fetch|guzzle/i';

    protected ?array $pending = null;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->pending = $this->shouldTrack($request, $response) ? $this->row($request) : null;
        } catch (\Throwable $e) {
            $this->pending = null;
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->pending) {
            return;
        }

        try {
            PageView::create($this->pending);

            // Keep the table small: now and then, drop views older than 12 months.
            if (random_int(1, 500) === 1) {
                PageView::where('created_at', '<', now()->subYear())->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('Page view not recorded: '.$e->getMessage());
        } finally {
            $this->pending = null;
        }
    }

    protected function shouldTrack(Request $request, Response $response): bool
    {
        $route = $request->route()?->getName();

        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200 || ! isset(self::ROUTES[$route])) {
            return false;
        }

        // Product pop-ups load over AJAX and count as product views; other AJAX/JSON doesn't.
        if ($route !== 'products.show' && ($request->ajax() || $request->expectsJson())) {
            return false;
        }

        $agent = (string) $request->userAgent();
        if ($agent === '' || preg_match(self::BOTS, $agent)) {
            return false;
        }

        // Browser prefetches aren't real visits.
        $purpose = strtolower((string) ($request->header('Purpose') ?? $request->header('Sec-Purpose')));
        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) {
            return false;
        }

        $user = $request->user();
        if ($user instanceof User && $user->hasAnyRole(User::PANEL_ROLES)) {
            return false;
        }

        return true;
    }

    protected function row(Request $request): array
    {
        $type = self::ROUTES[$request->route()->getName()];

        return [
            'page_type' => $type,
            'path' => substr('/'.ltrim($request->path(), '/'), 0, 255),
            'subject' => in_array($type, ['product', 'blog_post']) ? substr((string) $request->route('slug'), 0, 255) : null,
            'visitor_hash' => hash('sha256', now()->toDateString().'|'.$request->ip().'|'.$request->userAgent().'|'.config('app.key')),
            'source' => self::source($request),
            'created_at' => now(),
        ];
    }

    /** Where the visitor came from, in plain words. 'Internal' = clicked a link on this site. */
    public static function source(Request $request): string
    {
        $utm = strtolower(trim((string) $request->query('utm_source')));
        $host = strtolower((string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST));
        $host = preg_replace('/^(www\.|m\.|l\.|lm\.)/', '', $host);

        if ($utm === '' && $host !== '' && $host === preg_replace('/^www\./', '', strtolower($request->getHost()))) {
            return 'Internal';
        }

        $name = $utm !== '' ? $utm : $host;
        if ($name === '') {
            return 'Direct';
        }

        $known = [
            'google' => 'Google', 'bing' => 'Bing', 'yahoo' => 'Yahoo', 'duckduckgo' => 'DuckDuckGo',
            'instagram' => 'Instagram', 'facebook' => 'Facebook', 'fb' => 'Facebook', 'tiktok' => 'TikTok',
            'whatsapp' => 'WhatsApp', 'wa.me' => 'WhatsApp', 't.co' => 'X (Twitter)', 'twitter' => 'X (Twitter)', 'x.com' => 'X (Twitter)',
            'pinterest' => 'Pinterest', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'snapchat' => 'Snapchat',
            'paypal' => 'PayPal', 'squareup' => 'Square',
        ];
        foreach ($known as $needle => $label) {
            if ($name === $needle || str_starts_with($name, $needle.'.') || str_contains($name, '.'.$needle.'.')) {
                return $label;
            }
        }

        return substr($name, 0, 50);
    }
}
