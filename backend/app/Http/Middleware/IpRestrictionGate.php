<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\IpRestriction;
use App\Support\SecurityRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * IP block/allow rules from the security center. Root always bypasses
 * (lockout protection). When any active allow rule exists, non-matching
 * IPs are denied; block rules deny matching IPs.
 */
class IpRestrictionGate
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            if ($request->is('api/health')) {
                return $next($request);
            }
            $user = $request->user();
            if ($user !== null && method_exists($user, 'isRoot') && $user->isRoot()) {
                return $next($request);
            }
            if (! Schema::hasTable('ip_restrictions')) {
                return $next($request);
            }
            $rules = Cache::remember('ph.ip_rules.v1', 60, fn () => IpRestriction::query()
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->get(['type', 'ip_or_cidr'])
                ->map(fn ($r) => ['type' => $r->type, 'ip_or_cidr' => $r->ip_or_cidr])
                ->all());
            if ($rules === []) {
                return $next($request);
            }
            $ip = (string) $request->ip();
            $blocked = false;
            $allowRules = array_filter($rules, fn ($r) => $r['type'] === 'allow');
            foreach ($rules as $rule) {
                if ($rule['type'] === 'block' && SecurityRecorder::ipMatches($ip, $rule['ip_or_cidr'])) {
                    $blocked = true;
                    break;
                }
            }
            if (! $blocked && $allowRules !== []) {
                $allowed = false;
                foreach ($allowRules as $rule) {
                    if (SecurityRecorder::ipMatches($ip, $rule['ip_or_cidr'])) {
                        $allowed = true;
                        break;
                    }
                }
                $blocked = ! $allowed;
            }
            if ($blocked) {
                SecurityRecorder::event($request, 'ip_blocked', 'warning', null, ['ip' => $ip]);
                throw new ApiException(
                    'ip_restricted',
                    403,
                    'Access from this network is restricted.',
                    'এই নেটওয়ার্ক থেকে প্রবেশ সীমাবদ্ধ।',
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
            Cache::forget('ph.ip_rules.v1');
        } catch (Throwable) {
        }
    }
}
