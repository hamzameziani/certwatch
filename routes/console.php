<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CertWatch scheduler: reserve due checks, recover stalled runs, re-dispatch pending alerts.
Schedule::command('certwatch:schedule')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer();

// CertWatch retention: prune old check and alert history in bounded chunks.
Schedule::command('certwatch:prune')
    ->dailyAt('03:15')
    ->withoutOverlapping(60)
    ->onOneServer();
