<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\OauthAccount;
use App\Models\User;
use App\Support\UserSerializer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Session-cookie auth (no Sanctum). Passwords are hashed with whatever
 * driver config/hashing.php selects (argon2id per project config).
 *
 * Optional hardening, enabled purely by env:
 *  - TURNSTILE_SECRET: when set, register/login require a valid Cloudflare
 *    Turnstile token (`cf-turnstile-response`) and fail closed. When unset
 *    the check is skipped (local dev).
 *  - GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET: when unset the Google routes
 *    return a typed 501 `google_not_configured`.
 */
class AuthController extends Controller
{
    public function csrfCookie(Request $request): JsonResponse
    {
        // Touching the session token also queues the XSRF-TOKEN cookie via
        // VerifyCsrfToken. SPA sends the token back as X-CSRF-TOKEN.
        return response()->json(['csrf_token' => csrf_token()]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:10', 'max:200', 'confirmed'],
            'locale' => ['sometimes', 'nullable', Rule::in(['bn', 'en'])],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'cf-turnstile-response' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $this->verifyTurnstile($request);

        $user = new User;
        $user->forceFill($this->onlyExistingColumns($user, [
            'name' => trim($data['name']),
            'email' => Str::lower(trim($data['email'])),
            'password' => Hash::make($data['password']),
            'role' => 'student',
            'status' => 'active',
            'locale' => $data['locale'] ?? 'bn',
            'phone' => $data['phone'] ?? null,
        ]))->save();

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['user' => UserSerializer::make($user)], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
            'cf-turnstile-response' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $this->verifyTurnstile($request);

        $user = User::query()
            ->where('email', Str::lower(trim($data['email'])))
            ->first();

        // Generic failure for unknown email AND wrong password alike, and
        // run a hash check either way to blunt timing-based enumeration.
        $passwordOk = $user !== null
            ? Hash::check($data['password'], (string) $user->password)
            : Hash::check($data['password'], Hash::make(Str::random(32)));

        if ($user === null || ! $passwordOk) {
            throw new ApiException(
                'invalid_credentials',
                401,
                'Email or password is incorrect.',
                'ইমেইল বা পাসওয়ার্ড সঠিক নয়।',
            );
        }

        if (! $this->isActive($user)) {
            throw new ApiException(
                'account_restricted',
                403,
                'Your account is restricted. Please contact support.',
                'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
            );
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['user' => UserSerializer::make($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['status' => 'ok', 'message_en' => 'Logged out.', 'message_bn' => 'লগ আউট হয়েছে।']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            throw new ApiException('unauthenticated', 401, 'Please log in to continue.', 'অনুগ্রহ করে লগ ইন করুন।');
        }

        return response()->json(['user' => UserSerializer::make($user)]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
        ]);

        $email = Str::lower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            $plainToken = Str::random(64);

            DB::table('password_reset_tokens')->where('email', $email)->delete();
            DB::table('password_reset_tokens')->insert([
                'email' => $email,
                // Only the hash is stored; the plain token exists solely in
                // the email sent to the account owner.
                'token' => hash('sha256', $plainToken),
                'created_at' => now(),
            ]);

            $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
            $link = $frontend !== ''
                ? $frontend.'/reset-password?token='.urlencode($plainToken).'&email='.urlencode($email)
                : null;

            $body = "Porikkhar Hall password reset\n\n"
                .($link !== null
                    ? "Reset your password within 60 minutes:\n{$link}\n"
                    : "Your password reset token (valid 60 minutes):\n{$plainToken}\n")
                ."\nIf you did not request this, ignore this email.\n";

            try {
                Mail::raw($body, function ($message) use ($email) {
                    $message->to($email)->subject('Porikkhar Hall — password reset');
                });
            } catch (Throwable $e) {
                // Never leak mail/config state to the caller.
                Log::warning('Password reset mail failed', ['error' => $e->getMessage()]);
            }
        }

        // Always the same generic success, whether or not the email exists.
        return response()->json([
            'status' => 'ok',
            'message_en' => 'If an account exists for that email, a reset link has been sent.',
            'message_bn' => 'ওই ইমেইলে অ্যাকাউন্ট থাকলে রিসেট লিংক পাঠানো হয়েছে।',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'token' => ['required', 'string', 'max:512'],
            'password' => ['required', 'string', 'min:10', 'max:200', 'confirmed'],
        ]);

        $email = Str::lower(trim($data['email']));
        $row = DB::table('password_reset_tokens')->where('email', $email)->first();

        $valid = $row !== null
            && hash_equals((string) $row->token, hash('sha256', $data['token']))
            && $row->created_at !== null
            && now()->diffInMinutes($row->created_at, absolute: true) <= 60
            && ! now()->isBefore($row->created_at);

        if (! $valid) {
            throw new ApiException(
                'invalid_reset_token',
                422,
                'This reset link is invalid or has expired. Please request a new one.',
                'এই রিসেট লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়ে গেছে। নতুন লিংক চান।',
            );
        }

        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            throw new ApiException(
                'invalid_reset_token',
                422,
                'This reset link is invalid or has expired. Please request a new one.',
                'এই রিসেট লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়ে গেছে। নতুন লিংক চান।',
            );
        }

        $user->forceFill($this->onlyExistingColumns($user, [
            'password' => Hash::make($data['password']),
            'remember_token' => Str::random(60),
        ]))->save();

        // Single use.
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json(['status' => 'ok', 'message_en' => 'Password reset. Please log in.', 'message_bn' => 'পাসওয়ার্ড রিসেট হয়েছে। অনুগ্রহ করে লগ ইন করুন।']);
    }

    // ------------------------------------------------------------------
    // Google sign-in: hand-rolled OIDC authorization-code flow with state
    // + PKCE (no Socialite dependency).
    // ------------------------------------------------------------------

    public function googleRedirect(Request $request): RedirectResponse|JsonResponse
    {
        [$clientId, $clientSecret] = $this->googleConfig();
        if ($clientId === '' || $clientSecret === '') {
            throw new ApiException(
                'google_not_configured',
                501,
                'Google sign-in is not available right now.',
                'Google দিয়ে লগ ইন এখন উপলব্ধ নয়।',
            );
        }

        $state = Str::random(64);
        $verifier = Str::random(96);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $request->session()->put('google_oauth', [
            'state' => $state,
            'verifier' => $verifier,
            'nonce' => Str::random(32),
        ]);

        $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $this->googleRedirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $request->session()->get('google_oauth.nonce'),
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);

        return redirect()->away($url);
    }

    public function googleCallback(Request $request): RedirectResponse|JsonResponse
    {
        [$clientId, $clientSecret] = $this->googleConfig();
        if ($clientId === '' || $clientSecret === '') {
            throw new ApiException(
                'google_not_configured',
                501,
                'Google sign-in is not available right now.',
                'Google দিয়ে লগ ইন এখন উপলব্ধ নয়।',
            );
        }

        $stored = $request->session()->pull('google_oauth');
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');

        if (! is_array($stored)
            || $code === ''
            || ! hash_equals((string) ($stored['state'] ?? ''), $state)) {
            throw new ApiException(
                'google_auth_failed',
                422,
                'Google sign-in failed. Please try again.',
                'Google দিয়ে লগ ইন ব্যর্থ হয়েছে। আবার চেষ্টা করুন।',
            );
        }

        try {
            $tokenResponse = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'code' => $code,
                'code_verifier' => (string) ($stored['verifier'] ?? ''),
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->googleRedirectUri(),
            ]);

            $accessToken = $tokenResponse->successful() ? $tokenResponse->json('access_token') : null;
            if (! is_string($accessToken) || $accessToken === '') {
                throw new \RuntimeException('token exchange failed');
            }

            $profile = Http::withToken($accessToken)->timeout(15)
                ->get('https://openidconnect.googleapis.com/v1/userinfo');

            if (! $profile->successful()) {
                throw new \RuntimeException('userinfo failed');
            }
            $claims = $profile->json();
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable) {
            throw new ApiException(
                'google_auth_failed',
                422,
                'Google sign-in failed. Please try again.',
                'Google দিয়ে লগ ইন ব্যর্থ হয়েছে। আবার চেষ্টা করুন।',
            );
        }

        $emailVerified = $claims['email_verified'] ?? false;
        $email = isset($claims['email']) ? Str::lower(trim((string) $claims['email'])) : '';
        $sub = isset($claims['sub']) ? (string) $claims['sub'] : '';

        if ($sub === '' || $email === '' || ! ($emailVerified === true || $emailVerified === 'true')) {
            throw new ApiException(
                'google_email_unverified',
                422,
                'Your Google email is not verified, so we cannot sign you in.',
                'আপনার Google ইমেইল যাচাই করা নয়, তাই লগ ইন করা যাচ্ছে না।',
            );
        }

        $user = DB::transaction(function () use ($claims, $email, $sub) {
            $user = null;

            if (class_exists(OauthAccount::class)) {
                $probe = new OauthAccount;
                $idColumn = Schema::hasColumn($probe->getTable(), 'provider_user_id')
                    ? 'provider_user_id'
                    : 'provider_id';
                $account = OauthAccount::query()
                    ->where('provider', 'google')
                    ->where($idColumn, $sub)
                    ->first();
                $user = $account?->user;
            }

            // Link by verified email, else create a fresh student account.
            $user ??= User::query()->where('email', $email)->first();

            if ($user === null) {
                $user = new User;
                $user->forceFill($this->onlyExistingColumns($user, [
                    'name' => (string) ($claims['name'] ?? Str::before($email, '@')),
                    'email' => $email,
                    'password' => Hash::make(Str::random(64)),
                    'role' => 'student',
                    'status' => 'active',
                    'locale' => 'bn',
                    'email_verified_at' => now(),
                ]))->save();
            } elseif ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            if (class_exists(OauthAccount::class)) {
                $account = new OauthAccount;
                $attributes = $this->onlyExistingColumns($account, [
                    'user_id' => $user->id,
                    'provider' => 'google',
                    'provider_user_id' => $sub,
                    'provider_id' => $sub,
                    'email' => $email,
                    'avatar' => $claims['picture'] ?? null,
                    'avatar_url' => $claims['picture'] ?? null,
                ]);
                // Keep exactly one provider-id alias.
                if (isset($attributes['provider_user_id'], $attributes['provider_id'])) {
                    unset($attributes['provider_id']);
                }
                if (isset($attributes['avatar'], $attributes['avatar_url'])) {
                    unset($attributes['avatar_url']);
                }

                $idColumn = isset($attributes['provider_user_id']) ? 'provider_user_id' : 'provider_id';
                OauthAccount::query()->updateOrCreate(
                    ['provider' => 'google', $idColumn => $sub],
                    $attributes,
                );
            }

            return $user;
        });

        if (! $this->isActive($user)) {
            throw new ApiException(
                'account_restricted',
                403,
                'Your account is restricted. Please contact support.',
                'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
            );
        }

        Auth::login($user);
        $request->session()->regenerate();

        $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
        if ($frontend !== '') {
            return redirect()->away($frontend.'/?auth=google');
        }

        return response()->json(['user' => UserSerializer::make($user)]);
    }

    // ------------------------------------------------------------------

    private function verifyTurnstile(Request $request): void
    {
        $secret = (string) (config('services.turnstile.secret') ?: '');
        if ($secret === '') {
            return; // Not configured (local dev): check skipped, see README.
        }

        $token = (string) $request->input('cf-turnstile-response', '');

        try {
            $response = Http::asForm()->timeout(10)->post(
                'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ],
            );
            $ok = $response->successful() && $response->json('success') === true;
        } catch (Throwable) {
            $ok = false; // Fail closed.
        }

        if ($token === '' || ! $ok) {
            throw new ApiException(
                'captcha_failed',
                422,
                'Verification failed. Please try again.',
                'যাচাই ব্যর্থ হয়েছে। আবার চেষ্টা করুন।',
            );
        }
    }

    /** @return array{0: string, 1: string} */
    private function googleConfig(): array
    {
        return [
            (string) (config('services.google.client_id') ?: ''),
            (string) (config('services.google.client_secret') ?: ''),
        ];
    }

    private function googleRedirectUri(): string
    {
        $configured = (string) (config('services.google.redirect') ?: '');

        return $configured !== '' ? $configured : url('/api/auth/google/callback');
    }

    private function isActive(User $user): bool
    {
        return method_exists($user, 'isActive')
            ? (bool) $user->isActive()
            : (($user->status ?? 'active') === 'active');
    }

    /**
     * Drop attributes whose column does not exist (yet), so this controller
     * stays correct against the final Part A schema.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function onlyExistingColumns(object $model, array $attributes): array
    {
        try {
            $table = $model->getTable();

            return array_filter(
                $attributes,
                fn ($key) => Schema::hasColumn($table, $key),
                ARRAY_FILTER_USE_KEY,
            );
        } catch (Throwable) {
            return $attributes;
        }
    }
}
