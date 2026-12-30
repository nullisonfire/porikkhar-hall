<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    public function test_health_and_unauthenticated_error_envelope(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJson(['status' => 'ok']);

        $this->assertErrorEnvelope($this->getJson('/api/auth/me'), 401, 'unauthenticated');
    }

    public function test_unauthenticated_api_request_without_json_accept_header_returns_401_json(): void
    {
        // Plain browser/curl request: no Accept: application/json. The api/*
        // surface must still answer the JSON error envelope with 401, never
        // a redirect to a (nonexistent) web login route or a 500.
        $response = $this->get('/api/auth/me', ['Accept' => 'text/html']);

        $this->assertErrorEnvelope($response, 401, 'unauthenticated');
        $response->assertHeader('Content-Type', 'application/json');
    }

    public function test_register_me_logout_flow(): void
    {
        // Verification-first (S-08): generic 201, no session, no user.
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Test Student',
            'email' => 'Student@Example.com',
            'password' => 'password1234',
            'password_confirmation' => 'password1234',
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('verification_required', true)
            ->assertJsonMissingPath('user');
        $this->assertNoKeysRecursive($response->json(), ['password', 'remember_token']);
        $this->assertErrorEnvelope($this->getJson('/api/auth/me'), 401, 'unauthenticated');

        // Login is blocked until the email is verified.
        $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => 'student@example.com', 'password' => 'password1234',
        ]), 403, 'email_not_verified');

        // Verify via the mailed token, then login works.
        $log = DB::table('email_logs')->where('to_email', 'student@example.com')
            ->where('template_key', 'email_verification')->first();
        $this->assertNotNull($log);
        preg_match('/token=([A-Za-z0-9]+)/', (string) $log->body, $m);
        $this->assertNotEmpty($m[1] ?? null);
        $this->postJson('/api/auth/email/verify', [
            'email' => 'student@example.com', 'token' => $m[1],
        ])->assertOk();

        $login = $this->postJson('/api/auth/login', [
            'email' => 'student@example.com', 'password' => 'password1234',
        ])->assertOk()->assertJsonPath('user.email', 'student@example.com')
            ->assertJsonPath('user.role', 'student');

        // A real browser carries the ph_device binding cookie set at
        // login; the test client must do the same (session-hijack gate).
        $deviceCookie = $login->getCookie(\App\Support\SessionBinding::DEVICE_COOKIE);
        $this->withCredentials()
            ->withCookie(\App\Support\SessionBinding::DEVICE_COOKIE, $deviceCookie->getValue());

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'student@example.com');

        $this->postJson('/api/auth/logout')->assertOk()->assertJson(['status' => 'ok']);

        $this->assertErrorEnvelope($this->getJson('/api/auth/me'), 401, 'unauthenticated');
    }

    public function test_login_success_and_generic_failure_for_wrong_password_and_unknown_email(): void
    {
        $user = $this->makeUser(password: 'correct-password');

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->postJson('/api/auth/logout')->assertOk();

        $wrongPassword = $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]), 401, 'invalid_credentials');

        $unknownEmail = $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => 'nobody-'.uniqid().'@example.com',
            'password' => 'wrong-password',
        ]), 401, 'invalid_credentials');

        // Indistinguishable apart from the per-request id (no enumeration).
        unset($wrongPassword['request_id'], $unknownEmail['request_id']);
        $this->assertSame($wrongPassword, $unknownEmail);
    }

    public function test_banned_user_cannot_login_and_suspended_user_is_blocked_on_me(): void
    {
        $banned = $this->makeUser(status: 'banned', password: 'correct-password');

        $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => $banned->email,
            'password' => 'correct-password',
        ]), 403, 'account_restricted');

        $suspended = $this->makeUser(status: 'suspended');
        $this->assertErrorEnvelope(
            $this->actingAs($suspended)->getJson('/api/auth/me'),
            403,
            'account_restricted',
        );

        // A restricted user can still log out cleanly.
        $this->actingAs($suspended)->postJson('/api/auth/logout')->assertOk();
    }

    public function test_google_endpoints_return_501_when_unconfigured(): void
    {
        $this->assertErrorEnvelope(
            $this->getJson('/api/auth/google/redirect'),
            501,
            'google_not_configured',
        );
        $this->assertErrorEnvelope(
            $this->getJson('/api/auth/google/callback'),
            501,
            'google_not_configured',
        );
    }

    // NOTE: split across two tests because the unnamed throttle:5,1 on
    // register/login/forgot/reset shares one bucket per client signature.
    public function test_forgot_password_stores_only_hashed_token(): void
    {
        $user = $this->makeUser(password: 'old-password-1');

        // Generic success for known and unknown emails alike.
        $this->postJson('/api/auth/password/forgot', ['email' => $user->email])
            ->assertOk()->assertJsonPath('status', 'ok');
        $this->postJson('/api/auth/password/forgot', ['email' => 'ghost-'.uniqid().'@example.com'])
            ->assertOk()->assertJsonPath('status', 'ok');

        $row = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($row, 'Forgot-password did not store a reset token');
        // Only a sha256 hash is stored...
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row->token);
        // ...so the stored value itself is not a usable token.
        $this->assertErrorEnvelope($this->postJson('/api/auth/password/reset', [
            'email' => $user->email,
            'token' => $row->token,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ]), 422, 'invalid_reset_token');
    }

    public function test_password_reset_works_and_token_is_single_use(): void
    {
        $user = $this->makeUser(password: 'old-password-1');

        // Seed a known plaintext token (stored hashed, as the app does).
        $plain = 'known-plain-reset-token-'.uniqid();
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => hash('sha256', $plain),
            'created_at' => now(),
        ]);

        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email,
            'token' => $plain,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk()->assertJson(['status' => 'ok']);

        $this->assertTrue(Hash::check('new-password-1', User::find($user->id)->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        // Reuse of the same token fails.
        $this->assertErrorEnvelope($this->postJson('/api/auth/password/reset', [
            'email' => $user->email,
            'token' => $plain,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ]), 422, 'invalid_reset_token');

        // And the new password logs in.
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'new-password-1',
        ])->assertOk();
    }
}
