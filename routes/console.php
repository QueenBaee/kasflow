<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('kasflow:billing-process')->dailyAt('00:15');
Schedule::command('kasflow:radius-reconcile --repair --dispatch-pending')->hourly();
