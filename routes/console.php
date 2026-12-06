<?php

use App\Models\IdempotencyKey;
use App\Models\OutboxMessage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// No withoutOverlapping(): a run killed mid-way would hold its lock for 24 hours; SKIP LOCKED makes parallel runs safe.
Schedule::command('outbox:relay')->everySecond();
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class, OutboxMessage::class]])->daily();
Schedule::command('queue:prune-failed', ['--hours' => 168])->daily();
