<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\DatabaseBackupSchedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('leave:accrue-monthly')->monthlyOn(1, '01:00')->withoutOverlapping();

app(DatabaseBackupSchedule::class)->register(Schedule::getFacadeRoot());
