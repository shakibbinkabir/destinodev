<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduler (PRD §3 + §6.4.3 + §6.4.7)
|--------------------------------------------------------------------------
|
| Hostinger fires `php artisan schedule:run` every minute via cron. The
| schedule runs:
|
|   - stock:sync hourly: re-syncs the One-Price Stock catalog. Skips
|     gracefully when credentials are CHANGE_ME placeholders.
|   - aucnet:sync at 09:15 / 13:15 / 19:15 JST: 30 min after AUCNET
|     regenerates its snapshot (08:45 / 12:45 / 18:45 JST). Skips gracefully
|     while AUCNET_SFTP_HOST is unset.
|   - exchange-rate:sync every 3 hours: re-scrapes MUFG for the USD→JPY rate
|     (T.T.B. − offset). Self-heals — keeps the last-known value when MUFG
|     publishes "----" (unconfirmed) outside its update windows.
|   - shipping-schedule:sync daily at 04:00 JST: re-scrapes the RoRo schedule
|     directory. Self-heals — keeps the last-known value if the source is down.
|   - queue:work --stop-when-empty every minute: drains the database queue
|     used by inquiry/review mailables. --stop-when-empty avoids the need
|     for a long-running supervisor process on shared hosting.
|
*/

Schedule::command('stock:sync')
    ->hourly()
    ->withoutOverlapping()
    ->onFailure(function (): void {
        Log::error('Scheduled stock:sync run failed — see prior log entries for the upstream error.');
    });

Schedule::command('aucnet:sync')
    ->cron('15 9,13,19 * * *')
    ->timezone('Asia/Tokyo')
    ->withoutOverlapping()
    ->onFailure(function (): void {
        Log::error('Scheduled aucnet:sync run failed — see prior log entries for the upstream error.');
    });

// AUCNET photos are cached on first view (AucnetImageController). Cars that
// sell take their photos with them; this bounds the rest to "viewed in the
// last 14 days" so ~74k listings can't fill the disk or inode quota. A photo
// viewed again after that is simply re-fetched from AUCNET. Linux `find` (prod).
Schedule::exec('find '.escapeshellarg(storage_path('app/private/aucnet')).' -name "*.jpg" -mtime +14 -delete'
    .' ; find '.escapeshellarg(storage_path('app/private/aucnet')).' -mindepth 1 -type d -empty -delete')
    ->dailyAt('04:30')
    ->timezone('Asia/Tokyo');

Schedule::command('exchange-rate:sync')
    ->everyThreeHours()
    ->withoutOverlapping()
    ->onFailure(function (): void {
        Log::error('Scheduled exchange-rate:sync run failed — see prior log entries for the upstream error.');
    });

Schedule::command('shipping-schedule:sync')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onFailure(function (): void {
        Log::error('Scheduled shipping-schedule:sync run failed — see prior log entries for the upstream error.');
    });

Schedule::command('queue:work --stop-when-empty --tries=3')
    ->everyMinute()
    ->withoutOverlapping();
