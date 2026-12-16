<?php

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Agent\Team\ContentDelivery;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ListingReview;
use App\Agent\Team\TeamArtifacts;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn (): int => app(EnvironmentCredentialVault::class)->purgeExpired())->everyMinute();
Schedule::command('site-clone:prune')->everyFifteenMinutes();

Artisan::command('team:recover', function (ContentDelivery $delivery, ContentTasks $tasks, ListingReview $reviews) {
    $delivery->recover($tasks);
    $reviews->recover();
})->purpose('Recover stalled content tasks and Feishu notifications');
Schedule::command('team:recover')->everyMinute()->withoutOverlapping(10);
Artisan::command('team:prune-orphans', function () {
    TeamArtifacts::pruneOrphans();
})->purpose('Remove unindexed output of terminated content steps');
Schedule::command('team:prune-orphans')->hourly()->withoutOverlapping();
