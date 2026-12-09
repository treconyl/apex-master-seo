<?php

namespace ApexSeo\Connector;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class ConnectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/apexseo.php', 'apexseo');
    }

    public function boot(): void
    {
        // Per email and IP, so one attacker cannot lock an account out from everywhere; plus a per-IP cap across emails.
        RateLimiter::for('apexseo-login', fn (Request $r) => [
            Limit::perMinute(5)->by(Str::lower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(20)->by('ip|'.$r->ip()),
        ]);
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/apexseo.php' => config_path('apexseo.php')], 'apexseo-config');
    }
}
