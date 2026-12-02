<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bookings:cancel-expired-pending')->everyMinute();
Schedule::command('orders:auto-schedule-preparing')->everyMinute();
Schedule::command('bookings:auto-complete')->everyMinute();

// Webhook dedup rows are only useful for gateway retries; Midtrans retries for a few days.
Schedule::call(fn () => DB::table('processed_webhook_events')->where('processed_at', '<', now()->subDays(30))->delete())->daily();
