<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    /**
     * Named rate limiters (S-07): auth buckets are keyed by email AND
     * IP+email AND a looser IP ceiling, so rotating IPs cannot stuff one
     * account and a shared school NAT does not lock out a whole cohort.
     * Authenticated mutation buckets are per-user.
     */
    public function boot(): void
    {
        $email = fn (Request $r): string => Str::lower(trim((string) $r->input('email', '')));
        $authBuckets = function (int $perEmail, int $perIpEmail, int $perIp) use ($email) {
            return function (Request $request) use ($email, $perEmail, $perIpEmail, $perIp): array {
                $limits = [Limit::perMinute($perIp)->by('ip:'.$request->ip())];
                if ($email($request) !== '') {
                    $limits[] = Limit::perMinute($perEmail)->by('email:'.$email($request));
                    $limits[] = Limit::perMinute($perIpEmail)->by('ip-email:'.$request->ip().'|'.$email($request));
                }

                return $limits;
            };
        };

        RateLimiter::for('auth-login', $authBuckets(10, 5, 60));
        RateLimiter::for('auth-register', $authBuckets(5, 5, 30));
        RateLimiter::for('auth-forgot', $authBuckets(3, 3, 30));
        RateLimiter::for('auth-reset', $authBuckets(5, 5, 30));

        $perUser = fn (int $perMinute) => fn (Request $request): Limit => Limit::perMinute($perMinute)
            ->by('user:'.($request->user()?->id ?? $request->ip()));

        RateLimiter::for('voucher-redeem', $perUser(5));
        RateLimiter::for('orders', $perUser(10));
        RateLimiter::for('payments', $perUser(10));
        RateLimiter::for('exam-start', $perUser(20));
        RateLimiter::for('exam-submit', $perUser(30));
        RateLimiter::for('support-create', $perUser(5));
        RateLimiter::for('support-send', $perUser(20));
        RateLimiter::for('uploads', $perUser(30));
        RateLimiter::for('contact', fn (Request $request): array => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perMinute(3)->by('email:'.$email($request)),
        ]);
        RateLimiter::for('client-errors', fn (Request $request): Limit => Limit::perMinute(30)->by('ip:'.$request->ip()));
        RateLimiter::for('ai-import', $perUser(5));
        RateLimiter::for('email-send', $perUser(20));
        RateLimiter::for('api-global', fn (Request $request): Limit => Limit::perMinute(300)
            ->by($request->user() !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));

        // Production boot guards (S-02/S-25/S-31): fail loudly instead of
        // silently shipping cookie sessions / debug / no captcha.
        if ($this->app->environment('production')) {
            if (config('session.driver') === 'cookie') {
                throw new \RuntimeException('SESSION_DRIVER=cookie nullifies session revocation; use database.');
            }
            if (config('app.debug')) {
                throw new \RuntimeException('APP_DEBUG must be false in production.');
            }
            if (empty(config('services.turnstile.secret')) && ! env('TURNSTILE_OPT_OUT')) {
                throw new \RuntimeException('TURNSTILE_SECRET is required in production (or set TURNSTILE_OPT_OUT=1 explicitly).');
            }
        }
    }
}
