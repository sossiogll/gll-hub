<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('gllhub:sync-due')->everyMinute()->withoutOverlapping();
// Of its own, so an installation does not delay the syncs.
Schedule::command('gllhub:packages:apply')->everyMinute()->runInBackground();
