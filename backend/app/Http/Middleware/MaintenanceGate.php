<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Maintenance mode from system_settings.
 *
 * When active, non-staff (guests + students) get a typed 503
 * `maintenance_mode` on every API route except the small allowlist the
 * SPA needs to render the maintenance page and let staff sign in:
 * health, CSRF cookie, public site/settings + feature flags, content
 * blocks, policies, and auth login/logout/me (+ Google OAuth, whose
 * callback blocks students itself). Catalog and everything else is
 * closed. Admin/root bypass entirely.
 *
 * Student credential login is blocked in AuthController after the
 * password check (no session is created); this gate covers students
 * who were already signed in when maintenance started. Auto-expire:
 * once maintenance.ends_at passes, SettingsService::maintenance()
 * reports active=false and the gate lifts on its own.
 */
class MaintenanceGate
{
    /** @var list<string> */
    private array $except = [
        'api/health', 'api/csrf-cookie', 'api/site', 'api/public/settings',
        'api/feature-flags', 'api/content-blocks',
        'api/policies', 'api/policies/*',
        'api/auth/login', 'api/auth/logout', 'api/auth/me',
        'api/auth/google/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if ($request->is($this->except)) {
                return $next($request);
            }
            $user = $request->user();
            if ($user !== null && method_exists($user, 'isAdmin') && $user->isAdmin()) {
                return $next($request);
            }
            $maintenance = app(SettingsService::class)->maintenance();
            if ($maintenance['active']) {
                throw new ApiException(
                    'maintenance_mode',
                    503,
                    $maintenance['message_en'],
                    $maintenance['message_bn'],
                    [
                        'maintenance' => $maintenance,
                        'ends_at' => $maintenance['ends_at'],
                        'starts_at' => $maintenance['starts_at'],
                    ],
                );
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable) {
            // Settings unavailable (pre-migration): never block traffic.
        }

        return $next($request);
    }
}
