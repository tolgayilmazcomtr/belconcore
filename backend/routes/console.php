<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── Zamanlanmış görevler (scheduler: supervisord içinde `php artisan schedule:work`) ──
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('queue:prune-batches --hours=48')->daily();
Schedule::command('leads:sync-sheet')->everyTenMinutes()->withoutOverlapping(30);
Schedule::command('crm:sla-check')->everyTenMinutes()->withoutOverlapping(15);
