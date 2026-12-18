<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Budget perso : opérations récurrentes échues (aussi rattrapé à l'ouverture des pages du budget)
\Illuminate\Support\Facades\Schedule::command('budget:recurrences')->dailyAt('06:00');
