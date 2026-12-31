<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\OauthAccount;
use App\Models\User;
use App\Services\DeviceLimitService;
use App\Services\EmailService;
use App\Services\SettingsService;
use App\Support\AuditLogger;
use App\Support\SecurityRecorder;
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
    /** Precomputed argon2id hash so unknown-email logins run exactly one verify (S-23). */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=3,p=2$43QrOnKic4tpDMNFAWvjxQ$aGBk9o0Vue6vwQyMN49JjanT9gg7SKg16ssVPtr+yhI';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly EmailService $email,
        private readonly DeviceLimitService $deviceLimit,
    ) {}

    public function csrfCookie(Request $request): JsonResponse
    {
        // Touching the session token also queues the XSRF-TOKEN cookie via
        // VerifyCsrfToken. SPA sends the token back as X-CSRF-TOKEN.
        return response()->json(['csrf_token' => csrf_token()])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Verification-first registration (S-08): the response is identical
     * whether the email is new or already registered — same 201, same
     * body, no session, no user object. A new account must verify its
     * email before it can log in; a duplicate attempt mails the existing
     * owner a notice instead of creating anything. The password is
     * hashed in both paths so timing does not distinguish them either.
     */
    public function register(Request $request): JsonResponse
    {
        // CAPTCHA before any account-existence signal (S-08).
        $this->verifyTurnstile($request);

        if (! $this->settings->flagEnabled('registration')) {
            throw new ApiException('registration_closed', 403, 'Registration is currently closed.', 'নিবন্ধন এখন বন্ধ আছে।');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', 'min:10', 'max:200', 'confirmed'],
            'locale' => ['sometimes', 'nullable', Rule::in(['bn', 'en'])],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'accept_terms' => ['sometimes', 'boolean'],
            'accept_policies' => ['sometimes', 'boolean'],
            'cf-turnstile-response' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $email = Str::lower(trim($data['email']));
        $passwordHash = Hash::make($data['password']);
        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            // Notify the owner; create nothing, reveal nothing.
            $this->email->queueRaw(
                $existing->email,
                'Porikkhar Hall account',
                "Someone tried to register with this email address. If you already have an account, please log in or reset your password. If this was not you, ignore this message.\n",
                'registration_notice', null, (int) $existing->id,
            );
            AuditLogger::log($request, 'auth.register_duplicate', User::class, $existing->id, []);
        } else {
            try {
                $user = new User;
                $user->forceFill($this->onlyExistingColumns($user, [
                    'name' => trim($data['name']),
                    'email' => $email,
                    'password' => $passwordHash,
                    'role' => 'student',
                    'status' => 'active',
                    'locale' => $data['locale'] ?? 'bn',
                    'phone' => $data['phone'] ?? null,
                ]))->save();
            } catch (\Illuminate\Database\QueryException) {
                // Concurrent registration won the race: same generic reply.
                $user = null;
            }
            if ($user !== null) {
                $this->sendVerificationEmail($user);
                if (! empty($data['accept_terms']) || ! empty($data['accept_policies'])) {
                    $this->acceptCurrentPolicies($request, $user);
                }
                AuditLogger::log($request, 'auth.registered', User::class, $user->id, []);
                SecurityRecorder::event($request, 'registered', 'info', (int) $user->id, []);
            }
        }

        return response()->json([
            'status' => 'ok',
            'verification_required' => true,
            'message_en' => 'If this email can be registered, a verification link has been sent. Please verify your email, then log in.',
            'message_bn' => 'এই ইমেইলে নিবন্ধন করা গেলে যাচাই লিংক পাঠানো হয়েছে। অনুগ্রহ করে ইমেইল যাচাই করে লগ ইন করুন।',
        ], 201);
    }

    private function stampSession(Request $request): void
    {
        $request->session()->put('auth_login_at', time());
        $request->session()->put('auth_confirmed_at', time());
        // Bind session to this browser/IP + mint the device cookie
        // (SessionBindingGate rejects copied sessions elsewhere).
        \App\Support\SessionBinding::bind($request, withDevice: true);
    }

    /** Create the authenticated session (binding stamp included). */
    private function performLogin(Request $request, User $user): void
    {
        Auth::login($user);
        $request->session()->regenerate();
        $this->stampSession($request);
    }

    private function deviceLimitException(array $pending): ApiException
    {
        return new ApiException(
            'device_limit_reached', 409,
            'Maximum device limit reached. Log out a device below to continue.',
            'সর্বোচ্চ ডিভাইস সীমায় পৌঁছেছে। চালিয়ে যেতে নিচের একটি ডিভাইস লগ আউট করুন।',
            ['device_limit' => $pending],
        );
    }

    /** POST /auth/device-limit/status {pending_token} — modal refresh. */
    public function deviceLimitStatus(Request $request): JsonResponse
    {
        $data = $request->validate(['pending_token' => ['required', 'string', 'max:128']]);
        $row = $this->deviceLimit->resolvePending($request, $data['pending_token']);
        $user = User::query()->findOrFail($row->user_id);

        return response()->json(['device_limit' => $this->deviceLimit->payload($request, $user)]);
    }

    /** POST /auth/device-limit/logout-device {pending_token, fingerprint} */
    public function deviceLimitLogoutDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pending_token' => ['required', 'string', 'max:128'],
            'fingerprint' => ['required', 'string', 'max:64'],
        ]);
        $payload = $this->deviceLimit->logoutDevice($request, $data['pending_token'], $data['fingerprint']);

        return response()->json(['device_limit' => $payload]);
    }

    /**
     * POST /auth/device-limit/continue {pending_token}
     * Server re-counts seats at this moment (disabled-attribute removal
     * or a racing pending login cannot force entry); on success the
     * token is consumed atomically and the session is created.
     */
    public function deviceLimitContinue(Request $request): JsonResponse
    {
        $data = $request->validate(['pending_token' => ['required', 'string', 'max:128']]);
        $loggedIn = null;
        $pending = $this->deviceLimit->continuePending(
            $request,
            $data['pending_token'],
            function (User $user, string $method) use ($request, &$loggedIn): void {
                if (! $this->isActive($user)) {
                    throw new ApiException('account_restricted', 403,
                        'Your account is restricted. Please contact support.',
                        'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।');
                }
                $this->assertNotMaintenanceBlocked($request, $user, $user->email);
                $this->performLogin($request, $user);
                SecurityRecorder::loginAttempt($request, $user->email, true, (int) $user->id,
                    $method === 'google' ? 'google' : null);
                AuditLogger::log($request, 'auth.login', User::class, $user->id,
                    ['via' => 'device_limit_continue', 'method' => $method]);
                $loggedIn = $user;
            },
        );
        if ($pending !== null) {
            throw $this->deviceLimitException($pending + ['pending_token' => $data['pending_token']]);
        }

        return response()->json(['user' => UserSerializer::make($loggedIn)]);
    }

    /**
     * Maintenance login block: non-staff get the typed 503 maintenance
     * error (bn/en message + ends_at) and no session. Staff pass.
     */
    private function assertNotMaintenanceBlocked(Request $request, User $user, string $email): void
    {
        if ($user->isAdmin()) {
            return;
        }
        try {
            $maintenance = $this->settings->maintenance();
        } catch (Throwable) {
            return; // Settings unavailable: never block sign-in.
        }
        if (! $maintenance['active']) {
            return;
        }
        SecurityRecorder::loginAttempt($request, $email, false, (int) $user->id, 'maintenance_mode');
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

    private function acceptCurrentPolicies(Request $request, User $user): void
    {
        try {
            $policies = \App\Models\Policy::query()->where('status', 'published')
                ->orderByDesc('version')->get()->unique('kind');
            foreach ($policies as $policy) {
                \App\Models\PolicyAcceptance::query()->updateOrCreate(
                    ['user_id' => $user->id, 'policy_id' => $policy->id],
                    ['kind' => $policy->kind, 'version' => $policy->version,
                     'ip_address' => $request->ip(), 'accepted_at' => now()],
                );
            }
        } catch (Throwable) {
        }
    }

    /** Create a hashed, expiring verification token and mail the link. */
    public function sendVerificationEmail(User $user): void
    {
        try {
            if ($user->email_verified_at !== null || ! \Illuminate\Support\Facades\Schema::hasTable('email_verification_tokens')) {
                return;
            }
            // A fresh (<60s) token is not invalidated by repeat requests
            // (mail-bomb / link-killing guard, mirrors forgot-password).
            $fresh = DB::table('email_verification_tokens')->where('user_id', $user->id)
                ->whereNull('used_at')->where('created_at', '>', now()->subSeconds(60))->exists();
            if ($fresh) {
                return;
            }
            $plain = Str::random(64);
            DB::table('email_verification_tokens')->where('user_id', $user->id)->whereNull('used_at')->delete();
            DB::table('email_verification_tokens')->insert([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plain),
                'expires_at' => now()->addHours(24),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
            $link = $frontend !== ''
                ? $frontend.'/verify-email#token='.urlencode($plain).'&email='.urlencode($user->email)
                : $plain;
            $this->email->queueToUser('email_verification', $user, ['link' => $link]);
        } catch (Throwable $e) {
            Log::warning('Verification mail failed', ['error' => $e->getMessage()]);
        }
    }

    /** POST /auth/email/verify {email, token} */
    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'token' => ['required', 'string', 'max:512'],
        ]);
        $user = User::query()->where('email', Str::lower(trim($data['email'])))->first();
        $row = $user !== null
            ? DB::table('email_verification_tokens')->where('user_id', $user->id)
                ->where('token_hash', hash('sha256', $data['token']))->whereNull('used_at')->first()
            : null;
        if ($user === null || $row === null || now()->greaterThan($row->expires_at)) {
            throw new ApiException('invalid_verification_token', 422, 'This verification link is invalid or has expired.', 'এই যাচাই লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়ে গেছে।');
        }
        DB::transaction(function () use ($user, $row): void {
            DB::table('email_verification_tokens')->where('id', $row->id)->update(['used_at' => now(), 'updated_at' => now()]);
            $user->forceFill(['email_verified_at' => now()])->save();
        });
        AuditLogger::log($request, 'auth.email_verified', User::class, $user->id, []);

        return response()->json(['status' => 'ok', 'message_en' => 'Email verified.', 'message_bn' => 'ইমেইল যাচাই হয়েছে।']);
    }

    /**
     * POST /auth/email/resend — authenticated, or public with {email}
     * (an unverified user cannot log in yet, S-08). Always generic.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
        ]);
        $user = $request->user();
        if ($user === null && ! empty($data['email'])) {
            $user = User::query()->where('email', Str::lower(trim($data['email'])))->first();
        }
        if ($user !== null && $user->email_verified_at === null) {
            $this->sendVerificationEmail($user);
        }

        return response()->json(['status' => 'ok', 'message_en' => 'If verification is needed, a new link has been sent.', 'message_bn' => 'যাচাই প্রয়োজন হলে নতুন লিংক পাঠানো হয়েছে।']);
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

        // Exactly one verify in every path (unknown email, null password,
        // wrong password) against a same-cost hash (S-23).
        $hash = $user !== null && $user->password !== null ? (string) $user->password : self::DUMMY_HASH;
        $passwordOk = Hash::check($data['password'], $hash) && $user !== null && $user->password !== null;

        if ($user === null || ! $passwordOk) {
            SecurityRecorder::loginAttempt($request, $data['email'], false, $user?->id !== null ? (int) $user->id : null, 'invalid_credentials');
            AuditLogger::log($request, 'auth.login_failed', User::class, $user?->id, ['email' => Str::lower(trim($data['email']))]);
            throw new ApiException(
                'invalid_credentials',
                401,
                'Email or password is incorrect.',
                'ইমেইল বা পাসওয়ার্ড সঠিক নয়।',
            );
        }

        if (! $this->isActive($user)) {
            SecurityRecorder::loginAttempt($request, $data['email'], false, (int) $user->id, 'account_restricted');
            throw new ApiException(
                'account_restricted',
                403,
                'Your account is restricted. Please contact support.',
                'আপনার অ্যাকাউন্টটি সীমাবদ্ধ করা হয়েছে। অনুগ্রহ করে সাপোর্টে যোগাযোগ করুন।',
            );
        }

        // Verification-first (S-08): only revealed after the correct
        // password, so it is not an enumeration oracle.
        if ($user->email_verified_at === null) {
            SecurityRecorder::loginAttempt($request, $data['email'], false, (int) $user->id, 'email_not_verified');
            throw new ApiException(
                'email_not_verified',
                403,
                'Please verify your email before logging in. Check your inbox for the verification link.',
                'লগ ইন করার আগে ইমেইল যাচাই করুন। যাচাই লিংকের জন্য ইনবক্স দেখুন।',
            );
        }

        // Maintenance: staff may sign in, students may not — checked
        // after credentials so the message is not an enumeration oracle,
        // and before Auth::login so no student session is created.
        $this->assertNotMaintenanceBlocked($request, $user, $data['email']);

        // Max-device gate: no session is created when full; the typed
        // 409 carries a pending-login token + device list for the modal.
        $pending = $this->deviceLimit->claimSeatAndLogin($request, $user, 'password',
            fn () => $this->performLogin($request, $user));
        if ($pending !== null) {
            throw $this->deviceLimitException($pending);
        }
        SecurityRecorder::loginAttempt($request, $data['email'], true, (int) $user->id);
        AuditLogger::log($request, 'auth.login', User::class, $user->id, []);

        return response()->json(['user' => UserSerializer::make($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($request->user() !== null) {
            AuditLogger::log($request, 'auth.logout', User::class, $request->user()->id, []);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['status' => 'ok', 'message_en' => 'Logged out.', 'message_bn' => 'লগ আউট হয়েছে।'])
            ->withCookie(\Illuminate\Support\Facades\Cookie::forget(\App\Support\SessionBinding::DEVICE_COOKIE));
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            throw new ApiException('unauthenticated', 401, 'Please log in to continue.', 'অনুগ্রহ করে লগ ইন করুন।');
        }

        return response()->json([
            'user' => UserSerializer::make($user),
            'policies' => \App\Http\Controllers\Api\SiteController::acceptanceStatus((int) $user->id),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->verifyTurnstile($request);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'cf-turnstile-response' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $email = Str::lower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            // A fresh (<60s) token is not invalidated by repeat requests,
            // so an attacker cannot mail-bomb / kill a victim's link (S-22).
            $existing = DB::table('password_reset_tokens')->where('email', $email)->first();
            $fresh = $existing !== null && $existing->created_at !== null
                && now()->diffInSeconds($existing->created_at, absolute: true) < 60;
            if (! $fresh) {
                $plainToken = Str::random(64);
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                DB::table('password_reset_tokens')->insert([
                    'email' => $email,
                    'token' => hash('sha256', $plainToken),
                    'created_at' => now(),
                ]);
                $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
                // Token in the fragment: never sent to servers/logs (S-59).
                $link = $frontend !== ''
                    ? $frontend.'/reset-password#token='.urlencode($plainToken).'&email='.urlencode($email)
                    : $plainToken;
                // Queued + logged; response timing does not depend on SMTP.
                $this->email->queueToUser('password_reset', $user, ['link' => $link]);
                AuditLogger::log($request, 'auth.password_reset_requested', User::class, $user->id, []);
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

        // Atomic single-use claim + session revocation (S-05/S-58): an
        // attacker session must not survive the victim's recovery.
        $claimed = DB::transaction(function () use ($user, $email, $data): bool {
            $deleted = DB::table('password_reset_tokens')
                ->where('email', $email)
                ->where('token', hash('sha256', $data['token']))
                ->delete();
            if ($deleted === 0) {
                return false;
            }
            $user->forceFill($this->onlyExistingColumns($user, [
                'password' => Hash::make($data['password']),
                'remember_token' => Str::random(60),
                // Reset link proves mailbox ownership (S-08 gate).
                'email_verified_at' => $user->email_verified_at ?? now(),
            ]))->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return true;
        });
        if (! $claimed) {
            throw new ApiException(
                'invalid_reset_token', 422,
                'This reset link is invalid or has expired. Please request a new one.',
                'এই রিসেট লিংকটি সঠিক নয় বা মেয়াদ শেষ হয়ে গেছে। নতুন লিংক চান।',
            );
        }
        AuditLogger::log($request, 'auth.password_reset', User::class, $user->id, []);
        SecurityRecorder::event($request, 'password_reset', 'warning', (int) $user->id, []);
        $this->email->queueRaw($user->email, 'Your password was reset', "Your Porikkhar Hall password was just reset and all sessions were signed out. If this was not you, contact support immediately.\n", 'password_changed', null, (int) $user->id);

        return response()->json(['status' => 'ok', 'message_en' => 'Password reset. Please log in.', 'message_bn' => 'পাসওয়ার্ড রিসেট হয়েছে। অনুগ্রহ করে লগ ইন করুন।']);
    }

    // ------------------------------------------------------------------
    // Google sign-in: hand-rolled OIDC authorization-code flow with state
    // + PKCE (no Socialite dependency).
    // ------------------------------------------------------------------

    public function googleRedirect(Request $request): RedirectResponse|JsonResponse
    {
        if (! $this->settings->flagEnabled('google_login')) {
            throw new ApiException('feature_disabled', 403, 'Google sign-in is currently unavailable.', 'Google দিয়ে লগ ইন এখন উপলব্ধ নয়।', ['feature' => 'google_login']);
        }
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

        if (! User::query()->where('email', $email)->exists()
            && ! \App\Models\OauthAccount::query()->where('provider', 'google')->where('provider_user_id', $sub)->exists()
            && ! $this->settings->flagEnabled('registration')) {
            throw new ApiException('registration_closed', 403, 'Registration is currently closed.', 'নিবন্ধন এখন বন্ধ আছে।');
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
            $linkedByEmail = false;
            if ($user === null) {
                $user = User::query()->where('email', $email)->first();
                $linkedByEmail = $user !== null;
            }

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
                // Pre-hijack defence (S-06): an unverified password account
                // may have been registered by an attacker with the victim's
                // email. Google proves mailbox ownership, so the existing
                // password is invalidated and its sessions revoked.
                $updates = ['email_verified_at' => now()];
                if ($linkedByEmail) {
                    $updates['password'] = Hash::make(Str::random(64));
                    $updates['remember_token'] = Str::random(60);
                }
                $user->forceFill($this->onlyExistingColumns($user, $updates))->save();
                if ($linkedByEmail) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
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

        $this->assertNotMaintenanceBlocked($request, $user, $email);

        $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
        // Max-device gate (Google path): pending token rides in the URL
        // fragment (never sent to servers/logs); SPA scrubs it and
        // opens the same device-limit modal.
        $pending = $this->deviceLimit->claimSeatAndLogin($request, $user, 'google',
            fn () => $this->performLogin($request, $user));
        if ($pending !== null) {
            if ($frontend !== '') {
                return redirect()->away($frontend.'/login#pending_login='.urlencode($pending['pending_token']));
            }
            throw $this->deviceLimitException($pending);
        }
        SecurityRecorder::loginAttempt($request, $email, true, (int) $user->id, 'google');
        AuditLogger::log($request, 'auth.google_login', User::class, $user->id, []);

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
            $expectedHost = parse_url((string) (config('services.frontend.url') ?: config('app.url')), PHP_URL_HOST);
            $hostname = $response->json('hostname');
            if ($ok && $expectedHost && $hostname && ! in_array($hostname, [$expectedHost, 'localhost', '127.0.0.1'], true)
                && ! app()->environment('local', 'testing')) {
                $ok = false;
            }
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
