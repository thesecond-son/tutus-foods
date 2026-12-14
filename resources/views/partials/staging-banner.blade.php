@if (app()->environment('staging'))
    {{-- Fixed to the bottom because the site header is fixed to the top. --}}
    <div style="position:fixed;left:0;right:0;bottom:0;z-index:2147483000;background:#1f2937;color:#fff;text-align:center;font-size:13px;padding:6px 12px;line-height:1.4;">
        Demo site: no real orders or payments. Pay by card with <strong>4111 1111 1111 1111</strong>, any future expiry, CVV 111 and any postcode, or use a PayPal sandbox account.
    </div>
    <style>body{padding-bottom:48px;}</style>
@endif
