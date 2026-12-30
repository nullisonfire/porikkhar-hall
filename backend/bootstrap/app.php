<?php

use App\Exceptions\ApiException;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\FeatureFlagGate;
use App\Http\Middleware\IpRestrictionGate;
use App\Http\Middleware\MaintenanceGate;
use App\Http\Middleware\PolicyGate;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SessionBindingGate;
use App\Http\Middleware\SessionLifetimeGate;
use App\Support\ApiError;
use App\Support\BilingualValidation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API-only backend: there is no web login page/route. Without this,
        // the framework default guest redirect resolves route('login') for
        // requests that do not expect JSON, throwing RouteNotFoundException
        // and turning unauthenticated api/* calls into 500s. Returning null
        // for api/* lets the AuthenticationException renderer below answer
        // the 401 JSON envelope regardless of the Accept header.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : '/',
        );

        // Trust only explicitly configured proxies (Cloudflare/cPanel
        // ranges via TRUSTED_PROXIES, comma-separated; never '*'), so
        // X-Forwarded-For/Proto are honoured for real client IP + HSTS
        // without letting clients spoof them (S-07).
        // '*' is never honoured: trusting every proxy lets any client
        // spoof X-Forwarded-For and defeat IP throttles (S-07).
        $trusted = array_filter(
            array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
            fn (string $proxy): bool => $proxy !== '' && $proxy !== '*',
        );
        if ($trusted !== []) {
            $middleware->trustProxies(at: $trusted);
        }
        // Stateful, session-cookie API (SPA on the same site) WITHOUT
        // Sanctum: the classic web session stack is appended to the api
        // group, so auth is the `web` guard + CSRF token. Clients first
        // GET /api/csrf-cookie, then send the token as X-CSRF-TOKEN
        // (or the XSRF-TOKEN cookie value as X-XSRF-TOKEN) on mutations.
        $middleware->api(append: [
            RequestId::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            VerifyCsrfToken::class,
            SecurityHeaders::class,
            EnsureAccountActive::class,
            SessionBindingGate::class,
            IpRestrictionGate::class,
            MaintenanceGate::class,
            PolicyGate::class,
            SessionLifetimeGate::class,
            'throttle:api-global',
        ]);

        $middleware->alias([
            'permission' => EnsurePermission::class,
            'active.account' => EnsureAccountActive::class,
            'feature' => FeatureFlagGate::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every api/* error uses the typed envelope:
        // { error: { code, message_en, message_bn, request_id, ... } }
        // No stack traces or internal messages ever leak.

        $exceptions->render(function (ApiException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::fromException($e, $request);
            }
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::response(
                    'validation_failed',
                    422,
                    'The given data was invalid.',
                    'দেওয়া তথ্য সঠিক নয়।',
                    ['errors' => $e->errors(), 'errors_bn' => BilingualValidation::translate($e->errors())],
                    $request,
                );
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::response(
                    'unauthenticated',
                    401,
                    'Please log in to continue.',
                    'অনুগ্রহ করে লগ ইন করুন।',
                    [],
                    $request,
                );
            }
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::response(
                    'forbidden',
                    403,
                    'You do not have permission to do this.',
                    'এটি করার অনুমতি আপনার নেই।',
                    [],
                    $request,
                );
            }
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::response(
                    'csrf_mismatch',
                    419,
                    'Your session expired. Please refresh and try again.',
                    'আপনার সেশন শেষ হয়ে গেছে। পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।',
                    [],
                    $request,
                );
            }
        });

        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiError::response(
                    'not_found',
                    404,
                    'The requested resource was not found.',
                    'অনুরোধ করা তথ্য পাওয়া যায়নি।',
                    [],
                    $request,
                );
            }
        });

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                $response = ApiError::response(
                    'too_many_requests',
                    429,
                    'Too many requests. Please wait and try again.',
                    'অনেক বেশি অনুরোধ করা হয়েছে। কিছুক্ষণ অপেক্ষা করে আবার চেষ্টা করুন।',
                    [],
                    $request,
                );
                foreach ($e->getHeaders() as $name => $value) {
                    $response->headers->set($name, $value);
                }

                return $response;
            }
        });

        // Catch-all for api/*: known HTTP statuses keep their status with a
        // generic typed body; anything else is a plain 500. The original
        // exception is still logged by the framework.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                [$code, $en, $bn] = match ($status) {
                    400 => ['bad_request', 'The request could not be understood.', 'অনুরোধটি বোঝা যায়নি।'],
                    401 => ['unauthenticated', 'Please log in to continue.', 'অনুগ্রহ করে লগ ইন করুন।'],
                    403 => ['forbidden', 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।'],
                    404 => ['not_found', 'The requested resource was not found.', 'অনুরোধ করা তথ্য পাওয়া যায়নি।'],
                    405 => ['method_not_allowed', 'This action is not allowed here.', 'এখানে এই কাজটি করা যাবে না।'],
                    409 => ['conflict', 'The request conflicts with the current state.', 'অনুরোধটি বর্তমান অবস্থার সঙ্গে সাংঘর্ষিক।'],
                    422 => ['validation_failed', 'The given data was invalid.', 'দেওয়া তথ্য সঠিক নয়।'],
                    429 => ['too_many_requests', 'Too many requests. Please wait and try again.', 'অনেক বেশি অনুরোধ করা হয়েছে। কিছুক্ষণ অপেক্ষা করে আবার চেষ্টা করুন।'],
                    default => ['server_error', 'Something went wrong on our side. Please try again later.', 'আমাদের পক্ষ থেকে সমস্যা হয়েছে। পরে আবার চেষ্টা করুন।'],
                };

                return ApiError::response($code, $status, $en, $bn, [], $request);
            }

            return ApiError::response(
                'server_error',
                500,
                'Something went wrong on our side. Please try again later.',
                'আমাদের পক্ষ থেকে সমস্যা হয়েছে। পরে আবার চেষ্টা করুন।',
                [],
                $request,
            );
        });
    })->create();
