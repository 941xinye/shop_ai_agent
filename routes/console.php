<?php

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn (): int => app(EnvironmentCredentialVault::class)->purgeExpired())->everyMinute();
Schedule::command('site-clone:prune')->everyFifteenMinutes();
