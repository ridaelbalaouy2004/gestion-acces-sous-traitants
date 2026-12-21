<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:send-document-expiration-alerts')
    ->dailyAt('08:00')
    ->timezone('Africa/Casablanca')
    ->withoutOverlapping();

Schedule::command('app:reject-expired-documents')
    ->dailyAt('08:00')
    ->timezone('Africa/Casablanca')
    ->withoutOverlapping();
