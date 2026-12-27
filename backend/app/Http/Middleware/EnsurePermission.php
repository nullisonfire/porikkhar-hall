<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RBAC gate, used as `permission:<key>` (e.g. permission:manage_questions).
 * Guests get 401, root bypasses, everyone else needs an explicit grant via
 * User::hasPermission($key).
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw new ApiException(
                'unauthenticated',
                401,
                'Please log in to continue.',
                'অনুগ্রহ করে লগ ইন করুন।',
            );
        }

        if (($user->role ?? null) === 'root') {
            return $next($request);
        }

        $allowed = method_exists($user, 'hasPermission') && (bool) $user->hasPermission($permission);

        if (! $allowed) {
            throw new ApiException(
                'forbidden',
                403,
                'You do not have permission to do this.',
                'এটি করার অনুমতি আপনার নেই।',
            );
        }

        return $next($request);
    }
}
