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
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $request->is($this->except)) {
            $active = method_exists($user, 'isActive')
                ? (bool) $user->isActive()
                : (($user->status ?? 'active') === 'active');

            if (! $active) {
                throw new ApiException(
                    'account_restricted',
                    403,
                    'Your account is restricted. Please contact support.',
                    'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
                );
            }
        }

        return $next($request);
    }
}
