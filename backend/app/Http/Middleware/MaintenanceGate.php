<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Maintenance mode from system_settings (admin/root bypass so operators
 * can still work; login/health/site/policies stay reachable so the SPA
 * can render the maintenance page and admins can sign in).
 */
class MaintenanceGate
{
    /** @var list<string> */
    private array $except = [
        'api/health', 'api/csrf-cookie', 'api/site', 'api/public/settings',
        'api/feature-flags', 'api/policies', 'api/policies/*',
        'api/auth/login', 'api/auth/logout', 'api/auth/me',
        'api/auth/google/*', 'api/catalog/*',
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
                    ['maintenance' => $maintenance],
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
