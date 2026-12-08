<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Complete PayPal orders that were paid but never finished on our side
// (browser closed, server error after capture). Needs the server cron:
// * * * * * cd /var/www/tutusfoods && php artisan schedule:run >> /dev/null 2>&1
\Illuminate\Support\Facades\Schedule::command('paypal:recover')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();
