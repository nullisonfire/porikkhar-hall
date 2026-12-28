<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RBAC gate, used as `permission:<key>` (e.g. permission:manage_questions).
 * Multiple keys (`permission:manage_students,manage_admins`) are any-of.
 * Guests get 401, root bypasses, everyone else needs an explicit grant via
 * User::hasPermission($key).
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $permission = implode(',', $permissions);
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

        $allowed = method_exists($user, 'hasPermission')
            && collect($permissions)->contains(fn ($key) => (bool) $user->hasPermission($key));

        if (! $allowed) {
            \App\Support\SecurityRecorder::event($request, 'permission_denied', 'warning', (int) $user->id, ['permission' => $permission, 'path' => $request->path()]);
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
