<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route gate: `feature:<key>` — 403 feature_disabled when the flag is off. */
class FeatureFlagGate
{
    public function handle(Request $request, Closure $next, string $flag): Response
    {
        if (! app(SettingsService::class)->flagEnabled($flag)) {
            throw new ApiException(
                'feature_disabled',
                403,
                'This feature is currently unavailable.',
                'এই সুবিধাটি এখন উপলব্ধ নয়।',
                ['feature' => $flag],
            );
        }

        return $next($request);
    }
}
