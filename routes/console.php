<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// SWS: refresh stock rollups and sweep for low-stock/expiry conditions.
Schedule::command('inventory:check-alerts')->dailyAt('01:00');
Schedule::command('procurement:send-approval-reminders')->dailyAt('01:05')->withoutOverlapping();
Schedule::command('suppliers:check-compliance')->dailyAt('01:15')->withoutOverlapping();
Schedule::command('procurement:close-expired-rfqs')->everyMinute()->withoutOverlapping();
Schedule::command('privacy:enforce-retention')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('reports:run-scheduled')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fleet:sync-transport-status')->everyTwoMinutes()->withoutOverlapping();
