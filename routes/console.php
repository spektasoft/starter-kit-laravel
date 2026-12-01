<?php

use App\Models\MfaLoginChallenge;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('auth:prune-mfa-login-challenges', function () {
    $expiredIds = MfaLoginChallenge::query()
        ->where('expires_at', '<=', now())
        ->limit(500)
        ->pluck('id');

    if ($expiredIds->isNotEmpty()) {
        MfaLoginChallenge::query()->whereIn('id', $expiredIds)->delete();
    }
})->purpose('Delete up to 500 expired MFA login challenges');

Schedule::command('auth:prune-mfa-login-challenges')->hourly();
