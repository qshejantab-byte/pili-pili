<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

// Phase 4b: callbacks can be lost, so unsettled MTN MoMo / Pesapal payments and refunds are polled.
Schedule::command('payments:reconcile')->everyMinute()->withoutOverlapping(5)->onOneServer();
