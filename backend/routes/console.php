<?php

use App\Jobs\QueueHeartbeatJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduler (shared cPanel: one cron line hitting schedule:run each minute)
|--------------------------------------------------------------------------
|   * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
|
| Queue work runs in short bursts because there is no daemon on shared
| hosting; every job is overlap-guarded.
|
| Times: dailyAt() below is wall-clock in the application timezone
| (APP_TIMEZONE, config/app.php — Asia/Dhaka in production, UTC if
| unset), NOT the cPanel server timezone. The cron line's own timezone
| does not matter because schedule:run fires every minute and Laravel
| decides what is due. Current daily jobs (APP_TIMEZONE):
|   02:30  ph:prune                 (off-peak cleanup)
|   03:00  ph:daily-backup          (after prune)
|   08:00  ph:subscription-notices  (morning, Dhaka time in production)
*/

// Memory/timeout guards keep a burst inside shared-hosting limits.
Schedule::command('queue:work --stop-when-empty --max-time=55 --memory=128 --timeout=50 --tries=3')
    ->everyMinute()->withoutOverlapping()->name('queue-burst');
Schedule::job(new QueueHeartbeatJob)->everyMinute()->name('queue-heartbeat');

Schedule::command('ph:expire-attempts')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ph:warm-cache')->hourly()->withoutOverlapping();
Schedule::command('ph:prune')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('ph:daily-backup')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('ph:subscription-notices')->dailyAt('08:00')->withoutOverlapping();
