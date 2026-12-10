<?php

use App\Modules\Analytics\Jobs\TrainPredictiveModels;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('inventory:check-forecasts')->dailyAt('08:00');
Schedule::job(new TrainPredictiveModels)->dailyAt('02:00');
