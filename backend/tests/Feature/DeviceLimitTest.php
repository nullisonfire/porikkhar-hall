<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class DeviceLimitTest extends TestCase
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

    private function enableLimit(int $max = 2): void
    {
        app(SettingsService::class)->setMany([
            'security.max_devices_enabled' => true,
            'security.max_devices' => $max,
        ]);
    }

    private function addDeviceSession(User $user, string $label = 'Chrome on Windows', ?int $lastActivity = null): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id,
            'ip_address' => '203.0.113.10', 'bound_ip' => '203.0.113.10',
            'user_agent' => 'Mozilla/5.0 Chrome/120', 'device_label' => $label,
            'device_hash' => hash('sha256', $id),
            'payload' => '', 'last_activity' => $lastActivity ?? time(),
        ]);

        return $id;
    }

    private function loginBlocked(User $user): array
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password1234',
        ]);
        $response->assertStatus(409)->assertJsonPath('error.code', 'device_limit_reached');
        $this->assertGuest();

        return $response->json('error.device_limit');
    }

    public function test_login_blocked_at_limit_then_logout_device_and_continue(): void
    {
        $this->enableLimit(2);
        $user = $this->makeUser();
        $this->addDeviceSession($user, 'Chrome on Windows');
        $second = $this->addDeviceSession($user, 'Safari on iOS');

        $pending = $this->loginBlocked($user);
        $this->assertSame(2, $pending['max_devices']);
        $this->assertSame(2, $pending['active_devices']);
        $this->assertFalse($pending['seat_available']);
        $this->assertCount(2, $pending['sessions']);
        $token = $pending['pending_token'];
        $this->assertNotEmpty($token);
        // Only the hash is stored.
        $this->assertDatabaseMissing('pending_logins', ['token_hash' => $token]);

        // Continue while still full: server rejects even though a
        // tampered frontend could enable the button.
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $token])
            ->assertStatus(409)->assertJsonPath('error.code', 'device_limit_reached')
            ->assertJsonPath('error.device_limit.seat_available', false);
        $this->assertGuest();

        // Log out one device -> seat frees -> continue logs in.
        $fingerprint = $pending['sessions'][0]['fingerprint'];
        $after = $this->postJson('/api/auth/device-limit/logout-device', [
            'pending_token' => $token, 'fingerprint' => $fingerprint,
        ])->assertOk()->json('device_limit');
        $this->assertTrue($after['seat_available']);
        $this->assertSame(1, $after['active_devices']);

        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $token])
            ->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'type' => 'device_limit_reached']);
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'type' => 'device_limit_login_completed']);
        unset($second);
    }

    public function test_pending_token_replay_expired_and_ua_bound(): void
    {
        $this->enableLimit(1);
        $user = $this->makeUser();
        $this->addDeviceSession($user);
        $pending = $this->loginBlocked($user);
        $token = $pending['pending_token'];

        // Different UA: token is bound to the login browser.
        $this->withHeaders(['User-Agent' => 'Totally Different Browser'])
            ->postJson('/api/auth/device-limit/status', ['pending_token' => $token])
            ->assertStatus(422)->assertJsonPath('error.code', 'pending_login_expired');
        $this->withHeaders(['User-Agent' => 'Symfony']);

        // Free the seat, continue once, replay must fail.
        $this->postJson('/api/auth/device-limit/logout-device', [
            'pending_token' => $token, 'fingerprint' => $pending['sessions'][0]['fingerprint'],
        ])->assertOk();
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $token])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $token])
            ->assertStatus(422)->assertJsonPath('error.code', 'pending_login_expired');

        // Expired token rejected.
        $this->addDeviceSession($user);
        $pending2 = $this->loginBlocked($user);
        DB::table('pending_logins')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/auth/device-limit/status', ['pending_token' => $pending2['pending_token']])
            ->assertStatus(422)->assertJsonPath('error.code', 'pending_login_expired');
    }

    public function test_two_pending_logins_only_one_gets_the_seat(): void
    {
        $this->enableLimit(1);
        $user = $this->makeUser();
        $this->addDeviceSession($user);
        $a = $this->loginBlocked($user);
        $b = $this->loginBlocked($user);

        // A frees the seat and continues first.
        $this->postJson('/api/auth/device-limit/logout-device', [
            'pending_token' => $a['pending_token'],
            'fingerprint' => $a['sessions'][0]['fingerprint'],
        ])->assertOk();
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $a['pending_token']])
            ->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        // Logout removed A's session row? Laravel invalidate deletes it,
        // so simulate A's device still holding the seat:
        if (DB::table('sessions')->where('user_id', $user->id)->count() === 0) {
            $this->addDeviceSession($user, 'Chrome on Android');
        }
        // B's continue re-counts: full again -> 409, no login.
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $b['pending_token']])
            ->assertStatus(409)->assertJsonPath('error.code', 'device_limit_reached');
        $this->assertGuest();
    }

    public function test_root_exempt_disabled_and_stale_sessions_pruned(): void
    {
        $user = $this->makeUser();
        $this->addDeviceSession($user);
        $this->addDeviceSession($user);
        // Disabled: no gate.
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])
            ->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();

        $this->enableLimit(1);
        // Stale sessions do not count (and are pruned).
        DB::table('sessions')->where('user_id', $user->id)
            ->update(['last_activity' => time() - ((int) config('session.lifetime', 120) + 5) * 60]);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])
            ->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();

        // Root exempt even with many devices.
        $root = $this->makeUser('root');
        $this->addDeviceSession($root);
        $this->addDeviceSession($root);
        $this->postJson('/api/auth/login', ['email' => $root->email, 'password' => 'password1234'])
            ->assertOk()->assertJsonPath('user.role', 'root');
    }

    public function test_google_login_blocked_redirects_with_pending_fragment(): void
    {
        $this->enableLimit(1);
        config([
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
            'services.frontend.url' => 'https://example.test',
        ]);
        $user = $this->makeUser();
        $this->addDeviceSession($user);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'openidconnect.googleapis.com/*' => Http::response([
                'sub' => 'google-sub-1', 'email' => $user->email,
                'email_verified' => true, 'name' => $user->name,
            ]),
        ]);

        $redirect = $this->get('/api/auth/google/redirect');
        $redirect->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $callback = $this->get('/api/auth/google/callback?code=abc&state='.urlencode($query['state']));
        $callback->assertRedirect();
        $location = (string) $callback->headers->get('Location');
        $this->assertStringStartsWith('https://example.test/login#pending_login=', $location);
        $this->assertGuest();

        $token = urldecode(substr($location, strpos($location, '#pending_login=') + 15));
        $status = $this->postJson('/api/auth/device-limit/status', ['pending_token' => $token])
            ->assertOk()->json('device_limit');
        $this->assertFalse($status['seat_available']);
        $this->postJson('/api/auth/device-limit/logout-device', [
            'pending_token' => $token, 'fingerprint' => $status['sessions'][0]['fingerprint'],
        ])->assertOk();
        $this->postJson('/api/auth/device-limit/continue', ['pending_token' => $token])
            ->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_settings_validation_and_root_only(): void
    {
        $root = $this->makeUser('root');
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_settings');

        // Admin cannot change max-device settings.
        $this->actingAs($admin)->putJson('/api/admin/site-settings', [
            'settings' => ['security.max_devices' => 3],
        ])->assertStatus(403);

        // Out of range rejected for root too.
        foreach ([0, 21] as $bad) {
            $this->actingAs($root)->putJson('/api/admin/site-settings', [
                'settings' => ['security.max_devices' => $bad], 'current_password' => 'password1234',
            ])->assertStatus(422);
        }
        $this->actingAs($root)->putJson('/api/admin/site-settings', [
            'settings' => [
                'security.max_devices_enabled' => true,
                'security.max_devices' => 3,
            ], 'current_password' => 'password1234',
        ])->assertOk();
        $this->assertTrue(app(SettingsService::class)->bool('security.max_devices_enabled'));
        $this->assertSame(3, app(SettingsService::class)->int('security.max_devices'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'site_settings.updated']);
    }
}
