<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        if ((bool) config('app.force_https', false)) {
            URL::forceScheme('https');
            URL::forceRootUrl((string) config('app.url'));
        }

        Gate::before(function (User $user): ?bool {
            return $user->isPlatformAdmin() ? true : null;
        });

        RateLimiter::for('api', function (Request $request): Limit {
            $key = $request->user()?->getKey() ?: $request->ip();
            $seconds = max(1, (int) config('resto.security.api_decay_seconds', 60));

            return (new Limit('', (int) config('resto.security.api_max_attempts', 120), $seconds))
                ->by('api:'.$key);
        });

        RateLimiter::for('sync', function (Request $request): Limit {
            $key = $request->user()?->getKey() ?: $request->ip();
            $tenant = $request->header('X-Tenant-Id') ?: 'global';
            $seconds = max(1, (int) config('resto.security.sync_decay_seconds', 60));

            return (new Limit('', (int) config('resto.security.sync_max_attempts', 30), $seconds))
                ->by('sync:'.$key.':'.$tenant);
        });

        RateLimiter::for('mfa', function (Request $request): Limit {
            $key = $request->user()?->getKey() ?: $request->ip();
            $seconds = max(1, (int) config('resto.security.mfa_decay_seconds', 60));

            return (new Limit('', (int) config('resto.security.mfa_max_attempts', 5), $seconds))
                ->by('mfa:'.$key);
        });

        RateLimiter::for('registration', function (Request $request): Limit {
            $key = Str::transliterate(Str::lower((string) $request->string('email')).'|'.$request->ip());
            $seconds = max(1, (int) config('resto.security.register_decay_seconds', 60));

            return (new Limit('', (int) config('resto.security.register_max_attempts', 3), $seconds))
                ->by('registration:'.$key);
        });

        RateLimiter::for('public-ordering', function (Request $request): Limit {
            $establishment = (string) $request->route('establishment');
            $key = $establishment.'|'.$request->ip();

            return Limit::perMinute(
                max(1, (int) config('resto.public_ordering.rate_limit_per_minute', 20)),
            )->by('public-ordering:'.$key);
        });
    }
}
