<?php

namespace Treconyl\ApexMasterSeo;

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
        RateLimiter::for('apexseo-login', function (Request $r): array {
            $email = $r->input('email');
            $key = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(5)->by($key.'|'.$r->ip()),
                Limit::perMinute(20)->by('ip|'.$r->ip()),
            ];
        });

        $actorKey = fn (Request $r): string => (string) ($r->user()?->getKey() ?? $r->ip());
        RateLimiter::for('apexseo-api', fn (Request $r) => Limit::perMinute(120)->by($actorKey($r)));
        RateLimiter::for('apexseo-mcp', fn (Request $r) => Limit::perMinute(60)->by($actorKey($r)));

        RateLimiter::for('apexseo-connector', fn (Request $r) => Limit::perMinute(30)->by('ip|'.$r->ip())); // public probe
        RateLimiter::for('apexseo-upload', fn (Request $r) => Limit::perMinute(20)->by($actorKey($r)));
        RateLimiter::for('apexseo-media-write', fn (Request $r) => Limit::perMinute(30)->by($actorKey($r)));

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'apexseo');
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/apexseo.php' => config_path('apexseo.php')], 'apexseo-config');
    }
}
