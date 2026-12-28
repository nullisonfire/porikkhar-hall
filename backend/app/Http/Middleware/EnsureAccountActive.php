<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suspended/banned accounts lose API access immediately, even with a live
 * session. Logout (and the public health/csrf probes) stay reachable so a
 * restricted user can still sign out cleanly.
 */
class EnsureAccountActive
{
    /** @var list<string> */
    private array $except = [
        'api/health',
        'api/csrf-cookie',
        'api/auth/logout',
        'api/auth/email/verify',
        'api/auth/email/resend',
        'api/site',
        'api/public/settings',
        'api/policies',
        'api/policies/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $request->is($this->except)) {
            $active = method_exists($user, 'isActive')
                ? (bool) $user->isActive()
                : (($user->status ?? 'active') === 'active');

            // Timed restriction that has expired no longer blocks.
            if (! $active && ($user->restricted_until ?? null) !== null
                && now()->greaterThanOrEqualTo($user->restricted_until)) {
                $active = true;
            }

            if (! $active) {
                throw new ApiException(
                    'account_restricted',
                    403,
                    'Your account is restricted. Please contact support.',
                    'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
                );
            }
        }

        // Optional verified-email requirement (feature flag, default off).
        // /auth/me stays reachable so the client can show the verify banner.
        if ($user !== null && ! $request->is([...$this->except, 'api/auth/me'])
            && ($user->email_verified_at ?? null) === null
            && ! (method_exists($user, 'isAdmin') && $user->isAdmin())) {
            try {
                if (app(\App\Services\SettingsService::class)->flagEnabled('email_verification_required', false)) {
                    throw new ApiException(
                        'email_not_verified',
                        403,
                        'Please verify your email to continue.',
                        'চালিয়ে যেতে ইমেইল যাচাই করুন।',
                    );
                }
            } catch (ApiException $e) {
                throw $e;
            } catch (\Throwable) {
            }
        }

        return $next($request);
    }
}
