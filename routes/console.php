<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

\Illuminate\Support\Facades\Schedule::command('orders:process-recurring')->everyMinute();
\Illuminate\Support\Facades\Schedule::command('orders:send-daily-summary')->everyMinute();

// Same every-minute pattern as above: each job checks for itself whether it is due and never repeats.
// The BOL email waits for the send time set on the Automation page; month-end runs once per month.
\Illuminate\Support\Facades\Schedule::command('bol:send-daily')->everyMinute();
\Illuminate\Support\Facades\Schedule::command('invoices:month-end-drafts')->everyMinute();
