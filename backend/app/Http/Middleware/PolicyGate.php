<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Policy;
use App\Models\PolicyAcceptance;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Re-acceptance gate: when a published policy has requires_acceptance,
 * signed-in students must accept the current version before using the
 * API (policy/site/auth-me/logout stay reachable). Admin/root bypass.
 */
class PolicyGate
{
    /** @var list<string> */
    private array $except = [
        'api/health', 'api/csrf-cookie', 'api/site', 'api/public/settings',
        'api/feature-flags', 'api/policies', 'api/policies/*',
        'api/auth/me', 'api/auth/logout', 'api/auth/login',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            if ($user === null || $request->is($this->except)) {
                return $next($request);
            }
            if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
                return $next($request);
            }
            if (! Schema::hasTable('policies')) {
                return $next($request);
            }
            $required = Cache::remember('ph.policies.required.v1', 60, fn () => Policy::query()
                ->where('status', 'published')->where('requires_acceptance', true)
                ->orderByDesc('version')->get(['id', 'kind', 'version'])
                ->unique('kind')
                ->map(fn ($p) => ['id' => (int) $p->id, 'kind' => $p->kind, 'version' => (int) $p->version])
                ->values()->all());
            if ($required === []) {
                return $next($request);
            }
            $acceptedIds = PolicyAcceptance::query()->where('user_id', $user->id)
                ->pluck('policy_id')->map(fn ($id) => (int) $id)->all();
            $pending = array_values(array_filter($required, fn ($p) => ! in_array($p['id'], $acceptedIds, true)));
            if ($pending !== []) {
                throw new ApiException(
                    'policy_acceptance_required',
                    403,
                    'Please review and accept the updated policy to continue.',
                    'চালিয়ে যেতে হালনাগাদ নীতিমালা পড়ে সম্মত হোন।',
                    ['pending_policies' => $pending],
                );
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable) {
        }

        return $next($request);
    }

    public static function forgetCache(): void
    {
        try {
            Cache::forget('ph.policies.required.v1');
        } catch (Throwable) {
        }
    }
}
