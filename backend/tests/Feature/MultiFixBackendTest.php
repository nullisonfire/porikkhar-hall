<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use App\Jobs\ProcessAiImportJob;
use App\Models\Announcement;
use App\Models\ImportBatch;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Multi-fix backend: maintenance gate + student login block, branding
 * round-trip, policies accept-all, announcement type, session-hijack
 * binding, AI import hardening.
 */
class MultiFixBackendTest extends TestCase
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

    private function adminWith(array $keys)
    {
        $a = $this->makeUser('admin');
        foreach ($keys as $k) {
            $this->grant($a, $k);
        }

        return $a;
    }

    private function setMaintenance(array $values): void
    {
        app(SettingsService::class)->setMany($values);
    }

    // ---- 1. Maintenance ---------------------------------------------------

    public function test_maintenance_blocks_student_login_and_routes_but_not_staff(): void
    {
        $student = $this->makeUser();
        $admin = $this->adminWith(['manage_maintenance']);
        $endsAt = now()->addHours(2)->toIso8601String();
        $this->setMaintenance([
            'maintenance.enabled' => true,
            'maintenance.message_en' => 'Back at noon',
            'maintenance.message_bn' => 'দুপুরে ফিরছি',
            'maintenance.ends_at' => $endsAt,
        ]);

        // Public payload carries the full maintenance object.
        $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('maintenance.enabled', true)
            ->assertJsonPath('maintenance.active', true)
            ->assertJsonPath('maintenance.message_en', 'Back at noon')
            ->assertJsonPath('maintenance.message_bn', 'দুপুরে ফিরছি')
            ->assertJsonPath('maintenance.ends_at', $endsAt);
        $this->getJson('/api/public/settings')->assertOk()
            ->assertJsonPath('maintenance.active', true);
        $this->getJson('/api/health')->assertOk();
        $this->getJson('/api/policies')->assertOk();
        $this->getJson('/api/policies/terms')->assertOk();

        // Guest + signed-in student: typed 503 everywhere else, catalog too.
        $this->getJson('/api/catalog/tracks')->assertStatus(503)
            ->assertJsonPath('error.code', 'maintenance_mode')
            ->assertJsonPath('error.ends_at', $endsAt)
            ->assertJsonPath('error.maintenance.message_bn', 'দুপুরে ফিরছি');
        $this->actingAs($student)->getJson('/api/dashboard')->assertStatus(503)
            ->assertJsonPath('error.code', 'maintenance_mode');
        // me/logout stay reachable for an already signed-in student.
        $this->actingAs($student)->getJson('/api/auth/me')->assertOk();

        // Student credential login: blocked after password check, no session.
        \Illuminate\Support\Facades\Auth::logout();
        $this->postJson('/api/auth/login', [
            'email' => $student->email, 'password' => 'password1234',
        ])->assertStatus(503)
            ->assertJsonPath('error.code', 'maintenance_mode')
            ->assertJsonPath('error.message_en', 'Back at noon')
            ->assertJsonPath('error.ends_at', $endsAt);
        $this->assertGuest();
        $this->assertDatabaseHas('login_attempts', [
            'user_id' => $student->id, 'success' => false, 'reason' => 'maintenance_mode',
        ]);
        // Wrong password still reads as invalid credentials (no oracle).
        $this->postJson('/api/auth/login', [
            'email' => $student->email, 'password' => 'wrong-password',
        ])->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');

        // Staff login + full access during maintenance.
        $adminLogin = $this->postJson('/api/auth/login', [
            'email' => $admin->email, 'password' => 'password1234',
        ])->assertOk()->assertJsonPath('user.role', 'admin');
        // Carry the ph_device cookie like the real staff browser;
        // without it the binding gate rightly rejects the session.
        $this->withCredentials()->withCookie(
            \App\Support\SessionBinding::DEVICE_COOKIE,
            $adminLogin->getCookie(\App\Support\SessionBinding::DEVICE_COOKIE)->getValue(),
        );
        $this->actingAs($admin)->getJson('/api/catalog/tracks')->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/maintenance')->assertOk()
            ->assertJsonPath('maintenance.active', true);

        // Admin turns it off through the endpoint (validation + audit).
        $this->actingAs($admin)->putJson('/api/admin/maintenance', ['enabled' => false])
            ->assertOk()->assertJsonPath('maintenance.active', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'maintenance.updated']);
        $this->postJson('/api/auth/login', [
            'email' => $student->email, 'password' => 'password1234',
        ])->assertOk();
        session()->flush();
    }

    public function test_maintenance_auto_expires_after_ends_at_and_waits_for_starts_at(): void
    {
        $student = $this->makeUser();

        // ends_at in the past: enabled stays true, active auto-expires.
        $this->setMaintenance([
            'maintenance.enabled' => true,
            'maintenance.ends_at' => now()->subMinute()->toIso8601String(),
        ]);
        $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('maintenance.enabled', true)
            ->assertJsonPath('maintenance.active', false);
        $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
        $this->postJson('/api/auth/login', [
            'email' => $student->email, 'password' => 'password1234',
        ])->assertOk();

        \Illuminate\Support\Facades\Auth::logout();
        session()->flush();

        // starts_at in the future: scheduled, not yet active.
        $this->setMaintenance([
            'maintenance.starts_at' => now()->addHour()->toIso8601String(),
            'maintenance.ends_at' => now()->addHours(3)->toIso8601String(),
        ]);
        $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('maintenance.active', false);
        $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
    }

    // ---- 2. Branding / landing round-trip ----------------------------------

    public function test_every_public_setting_round_trips_admin_save_to_public_payload(): void
    {
        $admin = $this->adminWith(['manage_settings']);

        // One distinctive value per registry key, by type.
        $values = [];
        foreach (SettingsService::REGISTRY as $key => [$type]) {
            $values[$key] = match (true) {
                $type === 'bool' => true,
                $type === 'int' => 7,
                $type === 'color' => '#123abc',
                $type === 'url' => 'https://cdn.example.com/'.str_replace('.', '-', $key).'.png',
                $type === 'email' => 'help@example.com',
                $type === 'array' => [['label_en' => 'X', 'label_bn' => 'এক্স', 'url' => 'https://example.com/x']],
                $type === 'datetime' => '2030-01-02T03:04',
                str_starts_with($type, 'enum:') => explode(',', substr($type, 5))[1] ?? explode(',', substr($type, 5))[0],
                default => 'VAL-'.$key,
            };
        }
        // Maintenance on would gate the public read for guests on
        // non-allowlisted routes; /site is allowlisted, but keep the
        // payload assertion honest with it off.
        $values['maintenance.enabled'] = false;

        // appearance.* (snowfall) is root-only: admins are rejected for
        // those keys, root saves them; both still round-trip.
        $appearance = array_filter($values,
            fn ($k) => str_starts_with($k, 'appearance.')
                || str_starts_with($k, 'security.max_devices'), ARRAY_FILTER_USE_KEY);
        // Root-only max-devices count must stay within 1-20.
        if (isset($appearance['security.max_devices'])) {
            $appearance['security.max_devices'] = 7;
            $values['security.max_devices'] = 7;
        }
        $adminValues = array_diff_key($values, $appearance);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => $appearance])
            ->assertStatus(403);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => $adminValues])
            ->assertOk();
        $root = $this->makeUser('root');
        $this->actingAs($root)->putJson('/api/admin/site-settings', ['settings' => $appearance])
            ->assertOk();

        $site = $this->getJson('/api/site')->assertOk()->json();
        $adminRead = $this->actingAs($admin)->getJson('/api/admin/site-settings')
            ->assertOk()->json('settings');

        foreach (SettingsService::REGISTRY as $key => [$type, , $public]) {
            $expected = $values[$key];
            if ($type === 'datetime') {
                // Stored + served as ISO-8601 with offset.
                $expected = \Carbon\Carbon::parse($expected)->toIso8601String();
            }
            // Every saveable key reads back through the admin endpoint.
            $this->assertSame($expected, $adminRead[$key] ?? null, "admin read-back {$key}");
            if (! $public) {
                continue;
            }
            // Every public key appears in the public payload, same value.
            [$group, $field] = explode('.', $key, 2);
            $actual = $group === 'maintenance'
                ? ($site['maintenance'][$field] ?? null)
                : ($group === 'cache' ? ($site['cache_version'] ?? null) : ($site[$group][$field] ?? null));
            $this->assertSame($expected, $actual, "public payload {$key}");
        }

        // Spot-check the newly added branding fields by name.
        $this->assertSame('VAL-site.seo_title_en', $site['site']['seo_title_en']);
        $this->assertSame('VAL-landing.hero_cta_text_bn', $site['landing']['hero_cta_text_bn']);
        $this->assertSame('https://cdn.example.com/landing-hero_cta_url.png', $site['landing']['hero_cta_url']);
        $this->assertSame('https://example.com/x', $site['site']['footer_links'][0]['url']);
        // Private security toggles never leak into the public payload.
        $this->assertArrayNotHasKey('security', $site);
    }

    public function test_branding_validation_rejects_unsafe_link_urls_and_bad_enum(): void
    {
        $admin = $this->adminWith(['manage_settings']);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => [
            'site.footer_links' => [['label_en' => 'Evil', 'url' => 'javascript:alert(1)']],
        ]])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => [
            'security.ip_tolerance' => 'anything-goes',
        ]])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => [
            'security.ip_tolerance' => 'subnet24', 'security.ua_binding' => false,
        ]])->assertOk();
        $this->assertSame('subnet24', app(SettingsService::class)->get('security.ip_tolerance'));
    }

    // ---- 3. Policies -------------------------------------------------------

    public function test_policies_list_content_accept_all_and_reaccept_on_version_bump(): void
    {
        $student = $this->makeUser();
        $admin = $this->adminWith(['manage_policies']);

        // Guest: full bn/en content + version for all three kinds.
        $list = $this->getJson('/api/policies')->assertOk()->json('data');
        $kinds = collect($list)->pluck('kind')->all();
        foreach (['terms', 'privacy', 'refund'] as $kind) {
            $this->assertContains($kind, $kinds);
            $row = collect($list)->firstWhere('kind', $kind);
            $this->assertNotEmpty($row['body_en']);
            $this->assertNotEmpty($row['body_bn']);
            $this->assertSame(1, $row['version']);
        }

        // Signed-in: accepted flags start false.
        $mine = $this->actingAs($student)->getJson('/api/policies')->assertOk()->json('data');
        $this->assertFalse(collect($mine)->firstWhere('kind', 'terms')['accepted']);
        $this->actingAs($student)->getJson('/api/policies/privacy')->assertOk()
            ->assertJsonPath('policy.accepted', false);

        // Accept all three at current version in one call.
        $res = $this->actingAs($student)->postJson('/api/policies/accept', ['all' => true])
            ->assertOk();
        $this->assertCount(3, $res->json('acceptances'));
        $this->assertSame(3, DB::table('policy_acceptances')->where('user_id', $student->id)->count());
        $status = $this->actingAs($student)->getJson('/api/policies/status')->assertOk()->json('data');
        foreach ($status as $row) {
            $this->assertTrue($row['accepted'], $row['kind']);
            $this->assertSame($row['version'], $row['accepted_version']);
            $this->assertFalse($row['pending']);
        }

        // Publish terms v2 requiring acceptance: re-accept required.
        $created = $this->actingAs($admin)->postJson('/api/admin/policies', [
            'kind' => 'terms', 'title_en' => 'Terms v2', 'title_bn' => 'শর্তাবলি v2',
            'body_en' => 'New terms body', 'body_bn' => 'নতুন শর্ত',
            'requires_acceptance' => true,
        ])->assertCreated();
        $this->actingAs($admin)->postJson('/api/admin/policies/'.$created->json('policy.id').'/publish', [])
            ->assertOk();
        \App\Http\Middleware\PolicyGate::forgetCache();

        $mine = $this->actingAs($student)->getJson('/api/policies')->assertOk()->json('data');
        $terms = collect($mine)->firstWhere('kind', 'terms');
        $this->assertSame(2, $terms['version']);
        $this->assertFalse($terms['accepted']);
        $this->assertTrue(collect($mine)->firstWhere('kind', 'privacy')['accepted']);
        // Gate blocks the API until re-acceptance; accept endpoint reachable.
        $this->actingAs($student)->getJson('/api/dashboard')->assertStatus(403)
            ->assertJsonPath('error.code', 'policy_acceptance_required');
        $this->actingAs($student)->postJson('/api/policies/accept', ['kind' => 'terms'])->assertOk();
        $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
        $this->assertDatabaseHas('policy_acceptances', [
            'user_id' => $student->id, 'kind' => 'terms', 'version' => 2,
        ]);
    }

    // ---- 5. Announcements ---------------------------------------------------

    public function test_announcement_type_round_trips_public_student_admin_and_dismissal(): void
    {
        $admin = $this->adminWith(['manage_announcements']);
        $student = $this->makeUser();

        foreach (['banner', 'modal', 'ticker'] as $type) {
            // Write via the `type` alias.
            $created = $this->actingAs($admin)->postJson('/api/admin/announcements', [
                'title_en' => 'Notice '.$type, 'title_bn' => 'নোটিশ',
                'body_en' => 'Body', 'body_bn' => 'বিবরণ',
                'type' => $type, 'target_type' => 'all', 'is_active' => true,
                'published_at' => now()->subMinute()->toIso8601String(),
                'ends_at' => now()->addDay()->toIso8601String(),
            ])->assertCreated();
            $created->assertJsonPath('announcement.type', $type)
                ->assertJsonPath('announcement.display_type', $type);
            $this->assertDatabaseHas('announcements', [
                'id' => $created->json('announcement.id'), 'display_type' => $type,
            ]);
        }
        // Invalid type rejected.
        $this->actingAs($admin)->postJson('/api/admin/announcements', [
            'title_en' => 'Bad', 'title_bn' => 'খারাপ', 'body_en' => 'B', 'body_bn' => 'ব',
            'type' => 'popup',
        ])->assertStatus(422);

        // Public + student payloads carry type/display_type.
        $public = $this->getJson('/api/catalog/announcements?per_page=10')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(
            ['banner', 'modal', 'ticker'],
            collect($public)->pluck('type')->all(),
        );
        $mine = $this->actingAs($student)->getJson('/api/announcements?per_page=10')
            ->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(
            ['banner', 'modal', 'ticker'],
            collect($mine)->pluck('display_type')->all(),
        );

        // Audience: role-targeted announcement hidden from public + students.
        Announcement::create([
            'title_en' => 'Admins only', 'title_bn' => 'শুধু অ্যাডমিন',
            'body_en' => 'Secret', 'body_bn' => 'গোপন', 'is_active' => true,
            'published_at' => now()->subMinute(), 'target_type' => 'role',
            'target_role' => 'admin', 'display_type' => 'modal',
        ]);
        // Schedule: future announcement hidden everywhere.
        Announcement::create([
            'title_en' => 'Future', 'title_bn' => 'ভবিষ্যৎ',
            'body_en' => 'Later', 'body_bn' => 'পরে', 'is_active' => true,
            'published_at' => now()->addDay(), 'target_type' => 'all',
            'display_type' => 'banner',
        ]);
        $public = $this->getJson('/api/catalog/announcements?per_page=10')->assertOk()->json('data');
        $this->assertNotContains('Admins only', collect($public)->pluck('title_en')->all());
        $this->assertNotContains('Future', collect($public)->pluck('title_en')->all());
        $mine = $this->actingAs($student)->getJson('/api/announcements?per_page=10')
            ->assertOk()->json('data');
        $this->assertNotContains('Admins only', collect($mine)->pluck('title_en')->all());

        // Dismissal removes it for that student only.
        $modal = collect($mine)->firstWhere('type', 'modal');
        $this->actingAs($student)->postJson('/api/announcements/'.$modal['id'].'/dismiss', [])
            ->assertOk();
        $mine = $this->actingAs($student)->getJson('/api/announcements?per_page=10')
            ->assertOk()->json('data');
        $this->assertNotContains($modal['id'], collect($mine)->pluck('id')->all());
        $other = $this->makeUser();
        $theirs = $this->actingAs($other)->getJson('/api/announcements?per_page=10')
            ->assertOk()->json('data');
        $this->assertContains($modal['id'], collect($theirs)->pluck('id')->all());
    }

    // ---- 4. Session hijack binding ------------------------------------------

    private function boundSession(string $ua, string $ip, ?string $deviceSecret = null): array
    {
        $session = [
            'auth_ua_hash' => \App\Support\SessionBinding::uaHash($ua),
            'auth_bound_ip' => $ip,
            'auth_device_label' => \App\Support\SessionBinding::deviceLabel($ua),
            'auth_login_at' => time(),
            'auth_confirmed_at' => time(),
        ];
        // Explicit null: withSession merges, so a hash stamped by an
        // earlier call in the same test must not leak into this one.
        $session['auth_device_hash'] = $deviceSecret !== null
            ? \App\Support\SessionBinding::deviceHash($deviceSecret)
            : null;

        return $session;
    }

    private function requestAs($user, array $session, string $ua, string $ip, ?string $deviceSecret = null, string $uri = '/api/dashboard')
    {
        $this->actingAs($user);
        $this->withCredentials();
        $this->withSession($session);
        // Test client persists cookies between calls; a copied session
        // in another browser would NOT carry the device cookie.
        $this->defaultCookies = [];
        if ($deviceSecret !== null) {
            $this->withCookie(\App\Support\SessionBinding::DEVICE_COOKIE, $deviceSecret);
        }

        return $this->withServerVariables([
            'REMOTE_ADDR' => $ip,
            'HTTP_USER_AGENT' => $ua,
        ])->getJson($uri);
    }

    public function test_copied_session_different_ua_rejected_original_still_works(): void
    {
        $student = $this->makeUser();
        // Real UAs: Edge carries an Edg/ token; Brave sends a plain
        // Chrome UA (no Brave token), so Chrome->Brave copies are
        // UA-identical and only the device cookie can catch them.
        $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36 Edg/120.0';
        $braveUa = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36';
        $session = $this->boundSession($ua, '203.0.113.10', 'device-secret-abc');

        // Original device: fine.
        $this->requestAs($student, $session, $ua, '203.0.113.10', 'device-secret-abc')
            ->assertOk();

        // Copied session in another browser (same IP, no device cookie).
        $this->requestAs($student, $session, $braveUa, '203.0.113.10')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'session_hijack_detected');
        $this->assertDatabaseHas('security_events', [
            'user_id' => $student->id, 'type' => 'session_hijack_detected', 'severity' => 'critical',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'security.session_hijack_detected']);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $student->id, 'type' => 'session_hijack_detected',
        ]);

        // Replay does not spam a second event/notification (dedupe).
        $this->requestAs($student, $session, $braveUa, '203.0.113.10')->assertStatus(401);
        $this->assertSame(1, DB::table('security_events')
            ->where('user_id', $student->id)->where('type', 'session_hijack_detected')->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $student->id)->where('type', 'session_hijack_detected')->count());

        // Original session untouched: correct UA/IP/device still works.
        $this->requestAs($student, $session, $ua, '203.0.113.10', 'device-secret-abc')
            ->assertOk();

        // Owner security page lists the event with bn/en labels.
        $events = $this->requestAs($student, $session, $ua, '203.0.113.10', 'device-secret-abc', '/api/security/events')
            ->assertOk()->json('data');
        $this->assertSame('session_hijack_detected', $events[0]['type']);
        $this->assertNotEmpty($events[0]['title_en']);
        $this->assertNotEmpty($events[0]['title_bn']);
        $overview = $this->requestAs($student, $session, $ua, '203.0.113.10', 'device-secret-abc', '/api/security/overview')
            ->assertOk();
        $overview->assertJsonPath('session_binding.ip_tolerance', 'strict');
        $this->assertNotEmpty($overview->json('security_events'));
    }

    public function test_ip_change_logout_strict_subnet24_and_toggles(): void
    {
        $student = $this->makeUser();
        $ua = 'Mozilla/5.0 (Linux; Android 14) Chrome/120.0 Mobile Safari/537.36';
        $session = $this->boundSession($ua, '203.0.113.10');

        // Strict (default): any IP change -> 401 + event, original IP fine.
        $this->requestAs($student, $session, $ua, '198.51.100.7')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'session_hijack_detected')
            ->assertJsonPath('error.reason', 'ip_changed');
        $this->requestAs($student, $session, $ua, '203.0.113.10')->assertOk();

        // subnet24 tolerance: same /24 passes, different /24 rejected.
        app(SettingsService::class)->set('security.ip_tolerance', 'subnet24');
        $this->requestAs($student, $session, $ua, '203.0.113.99')->assertOk();
        $this->requestAs($student, $session, $ua, '203.0.114.10')->assertStatus(401);

        // Toggles off: UA + IP changes allowed.
        app(SettingsService::class)->setMany([
            'security.ip_tolerance' => 'strict',
            'security.ua_binding' => false,
            'security.ip_change_logout' => false,
            'security.device_binding' => false,
        ]);
        $this->requestAs($student, $session, 'Totally Different Browser', '198.51.100.7')
            ->assertOk();
    }

    public function test_login_stamps_binding_and_device_cookie(): void
    {
        $student = $this->makeUser();
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X) Firefox/121.0';
        $response = $this->withHeaders(['User-Agent' => $ua])
            ->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password1234'])
            ->assertOk();
        $response->assertSessionHas('auth_ua_hash', \App\Support\SessionBinding::uaHash($ua));
        $response->assertSessionHas('auth_device_label', 'Firefox on macOS');
        $response->assertCookie(\App\Support\SessionBinding::DEVICE_COOKIE);
        $this->assertNotEmpty(session('auth_device_hash'));
        $this->assertNotEmpty(session('auth_bound_ip'));
    }

    public function test_announcement_type_filter_dashboard_audience_and_refund_in_site_payload(): void
    {
        $student = $this->makeUser();
        Announcement::create([
            'title_en' => 'Modal notice', 'title_bn' => 'মোডাল',
            'body_en' => 'B', 'body_bn' => 'ব', 'is_active' => true,
            'published_at' => now()->subMinute(), 'target_type' => 'role',
            'target_role' => 'student', 'display_type' => 'modal', 'is_important' => true,
        ]);
        Announcement::create([
            'title_en' => 'Banner notice', 'title_bn' => 'ব্যানার',
            'body_en' => 'B', 'body_bn' => 'ব', 'is_active' => true,
            'published_at' => now()->subMinute(), 'target_type' => 'all',
            'display_type' => 'banner',
        ]);

        // Per-surface queues via ?type= on student + public endpoints.
        $modals = $this->actingAs($student)->getJson('/api/announcements?type=modal')
            ->assertOk()->json('data');
        $this->assertSame(['Modal notice'], collect($modals)->pluck('title_en')->all());
        $this->assertSame('modal', $modals[0]['type']);
        $publicBanners = $this->getJson('/api/catalog/announcements?type=banner')
            ->assertOk()->json('data');
        $this->assertSame(['Banner notice'], collect($publicBanners)->pluck('title_en')->all());
        $this->actingAs($student)->getJson('/api/announcements?type=popup')->assertStatus(422);

        // Dashboard announcement uses the same audience rules (role-
        // targeted modal reaches the student, important first).
        $dashboard = $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
        $dashboard->assertJsonPath('dashboard.announcement.title_en', 'Modal notice')
            ->assertJsonPath('dashboard.announcement.type', 'modal');

        // Refund policy is in the public site payload + readable by kind.
        $site = $this->getJson('/api/site')->assertOk();
        $this->assertContains('refund', collect($site->json('policies'))->pluck('kind')->all());
        $this->assertNotEmpty($site->json('server_time'));
        $this->assertNotEmpty($site->json('timezone'));
        $this->getJson('/api/policies/refund')->assertOk()
            ->assertJsonPath('policy.kind', 'refund');
    }

    // ---- 6. AI import hardening ----------------------------------------------

    private function enableAi(): void
    {
        \App\Models\FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => 'test-key', 'services.gemini.model' => 'gemini-test']);
        Queue::fake(); // async AI import: drive the job explicitly
    }

    /** POST queues (202); run the job inline and poll the batch. */
    private function queueAndRunAi($admin, string $text)
    {
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => $text])
            ->assertStatus(202)->assertJsonPath('status', 'queued')->json('import_id');
        (new ProcessAiImportJob($importId))->handle(app(AiImportController::class));

        return $this->actingAs($admin)->getJson("/api/admin/imports/{$importId}")->assertOk();
    }

    private function aiPlanPayload(): array
    {
        return ['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['items' => [[
                'name_en' => 'Plan A', 'name_bn' => 'প্ল্যান এ', 'price' => 100, 'duration_days' => 30,
            ]]]),
        ]]]]]];
    }

    public function test_ai_import_provider_timeout_fails_typed(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => function () {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 25000 milliseconds');
        }]);
        $this->queueAndRunAi($admin, 'Plan A 100 taka')
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_timeout')
            ->assertJsonPath('import_batch.meta.error.code', 'ai_timeout');
        $this->assertSame('failed', ImportBatch::query()->value('status'));
    }

    public function test_ai_import_retries_once_on_provider_5xx_then_succeeds(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => 'boom'], 500)
            ->push($this->aiPlanPayload(), 200)]);
        $this->queueAndRunAi($admin, 'Plan A 100 taka 30 days')
            ->assertJsonPath('status', 'pending')->assertJsonPath('counts.valid', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => ($request['generationConfig']['maxOutputTokens'] ?? null) === 8192);
    }

    public function test_ai_import_provider_5xx_twice_and_quota_are_typed(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'boom'], 503)]);
        $this->queueAndRunAi($admin, 'Plan A')
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_unavailable')
            ->assertJsonPath('import_batch.meta.error.provider_status', 503);
        Http::assertSentCount(2);
    }

    public function test_ai_import_quota_and_invalid_json_are_typed(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota'], 429)]);
        $this->queueAndRunAi($admin, 'Plan A')
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_rate_limited')
            ->assertJsonPath('import_batch.meta.error.provider_status', 429);
    }

    public function test_ai_import_invalid_json_is_typed_422(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'not json at all']]]]],
        ], 200)]);
        $this->queueAndRunAi($admin, 'Plan A')
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_invalid_response');
    }

    public function test_ai_import_rejects_oversized_input_before_provider_call(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->enableAi();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->aiPlanPayload(), 200)]);

        $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', [
            'text' => str_repeat('a', 20001),
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'ai_input_too_large')
            ->assertJsonPath('error.max_chars', 20000)
            ->assertJsonPath('error.received_chars', 20001);
        Http::assertNothingSent();
    }
}
