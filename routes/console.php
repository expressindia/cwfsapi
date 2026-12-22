<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keep the single Fullscript OAuth token fresh. This does not affect Shopify auth.
app(Schedule::class)
    ->command('fullscript:refresh --if-expiring')
    ->everyMinute()
    ->withoutOverlapping();

// Continue with Fullscript events and shipments that did not finish.
app(Schedule::class)
    ->command('shipments:recover')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Find shipments whose webhook never arrived.
app(Schedule::class)
    ->command('shipments:recover --open-orders')
    ->daily()
    ->withoutOverlapping();

/*
Need to add 
app(Schedule::class)
    ->command('fullscript:products-sync')
    ->daily()
    ->withoutOverlapping();
*/