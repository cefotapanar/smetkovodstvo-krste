<?php

namespace App\Providers;

use App\Models\ApiToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Нашиот модел на токен ги носи и `last_ip` / `app_version`.
        Sanctum::usePersonalAccessTokenModel(ApiToken::class);

        // Објавата на пакет е стотина мали барања — свој бројач, да не го потроши туѓиот.
        RateLimiter::for('paketi', fn (Request $r) => Limit::perMinute(240)->by('paketi|'.$r->ip()));
    }
}
