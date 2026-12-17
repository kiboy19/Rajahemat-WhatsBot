<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('system:heartbeat')
    ->everyMinute();

Schedule::command('campaigns:tick')
    ->everyMinute()
    ->withoutOverlapping(2);

Schedule::command('forwarding:tick')
    ->everyMinute()
    ->withoutOverlapping(2);

Schedule::command('waha:sync-health')
    ->everyFiveMinutes()
    ->withoutOverlapping(5);

Schedule::command('app:prune-retention')
    ->dailyAt('02:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(30);
