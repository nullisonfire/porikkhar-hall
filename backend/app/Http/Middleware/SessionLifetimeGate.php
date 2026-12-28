<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Absolute session lifetime (S-26): a session dies N minutes after login
 * no matter how active it is (shorter for admin/root). Login stamps
 * auth_login_at; programmatic/test sessions without the stamp get one.
 */
class SessionLifetimeGate
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            if ($user !== null && $request->hasSession()) {
                $loginAt = $request->session()->get('auth_login_at');
                if (! is_int($loginAt)) {
                    $request->session()->put('auth_login_at', time());
                } else {
                    $capMinutes = (method_exists($user, 'isAdmin') && $user->isAdmin())
                        ? (int) config('session.admin_absolute_lifetime', 480)
                        : (int) config('session.absolute_lifetime', 720);
                    if ($capMinutes > 0 && time() - $loginAt > $capMinutes * 60
                        && ! $request->is('api/auth/logout')) {
                        Auth::logout();
                        $request->session()->invalidate();
                        throw new ApiException(
                            'session_expired', 401,
                            'Your session has expired. Please log in again.',
                            'আপনার সেশন শেষ হয়ে গেছে। আবার লগ ইন করুন।',
                        );
                    }
                }
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable) {
        }

        return $next($request);
    }
}
