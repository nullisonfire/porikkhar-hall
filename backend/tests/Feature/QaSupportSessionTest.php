<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Support\SessionBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/** QA batch 2026-12-29: session false positives, support privacy /
 *  attachments / polling-read, catalog tree counts, analytics
 *  answered definition, audit auth.login dedupe, favourites ids. */
class QaSupportSessionTest extends TestCase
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

    private function boundRequest($user, string $ua, string $ip, ?string $device, string $uri = '/api/dashboard')
    {
        $session = [
            'auth_ua_hash' => SessionBinding::uaHash('Mozilla/5.0 Chrome/120.0'),
            'auth_bound_ip' => '203.0.113.10',
            'auth_device_label' => 'Chrome on Windows',
            'auth_login_at' => time(),
            'auth_confirmed_at' => time(),
            'auth_device_hash' => SessionBinding::deviceHash('device-secret-abc'),
        ];
        $this->actingAs($user);
        $this->withCredentials();
        $this->withSession($session);
        // Test client persists cookies between calls in one test;
        // reset so "absent" really means absent.
        $this->defaultCookies = [];
        if ($device !== null) {
            $this->withCookie(SessionBinding::DEVICE_COOKIE, $device);
        }

        return $this->withServerVariables([
            'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua,
        ])->getJson($uri);
    }

    public function test_ip_rotation_and_ua_update_with_device_cookie_do_not_sign_out(): void
    {
        $user = $this->makeUser();
        // Carrier/Cloudflare IP change, same device cookie: allowed.
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0', '198.51.100.7', 'device-secret-abc')
            ->assertOk();
        // Browser update (UA change), same device cookie: allowed.
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/131.0', '203.0.113.10', 'device-secret-abc')
            ->assertOk();
        // No device cookie, UA+IP identical: REJECTED. This is the
        // copied-session-cookie-only case (Chrome->Brave sends the
        // same UA from the same household IP); re-minting here used
        // to bind the copy and lock the original browser out.
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0', '203.0.113.10', null)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'session_hijack_detected')
            ->assertJsonPath('error.reason', 'device_cookie_absent');
        // Original browser (device cookie present) still works.
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0', '203.0.113.10', 'device-secret-abc')
            ->assertOk();
    }

    public function test_copied_session_without_device_cookie_still_rejected(): void
    {
        $user = $this->makeUser();
        // Copied to another browser (UA drift, no device cookie).
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0 Brave/1.0', '203.0.113.10', null)
            ->assertStatus(401)->assertJsonPath('error.code', 'session_hijack_detected');
        // Different device cookie presented.
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0', '203.0.113.10', 'someone-elses-device')
            ->assertStatus(401)->assertJsonPath('error.reason', 'device_cookie_mismatch');
        // IP drift without device cookie (absent device is the
        // primary reason reported).
        $this->boundRequest($user, 'Mozilla/5.0 Chrome/120.0', '198.51.100.7', null)
            ->assertStatus(401)->assertJsonPath('error.reason', 'device_cookie_absent');
    }

    public function test_public_bootstrap_endpoints_never_nuke_session(): void
    {
        $user = $this->makeUser();
        foreach (['/api/site', '/api/csrf-cookie', '/api/catalog/tracks'] as $uri) {
            $this->boundRequest($user, 'Totally Different', '198.51.100.7', null, $uri)
                ->assertOk();
        }
        // Authenticated announcements are gated: a copied session is
        // rejected there, not served targeted content.
        $this->boundRequest($user, 'Totally Different', '198.51.100.7', null, '/api/announcements')
            ->assertStatus(401)->assertJsonPath('error.code', 'session_hijack_detected');
    }

    public function test_legacy_real_sessions_force_relogin_not_silent_bind(): void
    {
        $user = $this->makeUser();
        $loginKey = 'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class);
        $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36';

        // Pre-binding session: guard login key, no stamp at all.
        // Whoever presents it first (owner or copy) must re-login;
        // it must not silently bind to the presenter.
        $this->actingAs($user)->withCredentials()
            ->withSession([$loginKey => $user->id]);
        $this->defaultCookies = [];
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10', 'HTTP_USER_AGENT' => $ua])
            ->getJson('/api/dashboard')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'session_hijack_detected')
            ->assertJsonPath('error.reason', 'legacy_session_relogin_required');
        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id, 'type' => 'session_hijack_detected', 'severity' => 'critical',
        ]);

        // Stamped UA/IP but no device hash (pre-device-binding),
        // matching UA+IP, no device cookie: still forced re-login,
        // and no device cookie is minted for the presenter.
        $this->actingAs($user)->withCredentials()->withSession([
            $loginKey => $user->id,
            'auth_ua_hash' => SessionBinding::uaHash($ua),
            'auth_bound_ip' => '203.0.113.10',
            'auth_device_label' => 'Chrome on Windows',
            'auth_login_at' => time(),
        ]);
        $this->defaultCookies = [];
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10', 'HTTP_USER_AGENT' => $ua])
            ->getJson('/api/dashboard')
            ->assertStatus(401)
            ->assertJsonPath('error.reason', 'legacy_session_relogin_required');
        $response->assertCookieExpired(SessionBinding::DEVICE_COOKIE);
        $this->assertNull(session('auth_device_hash'));
    }

    public function test_real_login_copied_session_cookie_only_rejected_original_persists(): void
    {
        $user = $this->makeUser();
        $edgeUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';
        // Real Brave sends a plain Chrome UA (no Brave token).
        $braveUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

        $login = $this->withHeaders(['User-Agent' => $edgeUa])
            ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password1234'])
            ->assertOk();
        $device = $login->getCookie(SessionBinding::DEVICE_COOKIE);
        $this->assertNotNull($device);
        $boundHash = session('auth_device_hash');
        $this->assertNotEmpty($boundHash);

        // Original Edge browser: session + device cookie, same IP.
        $this->withCredentials();
        $this->defaultCookies = [];
        $this->withCookie(SessionBinding::DEVICE_COOKIE, $device->getValue())
            ->withHeaders(['User-Agent' => $edgeUa])
            ->getJson('/api/auth/me')->assertOk();

        // Copied session cookie only, in Brave, same IP, no device
        // cookie: rejected + security event + owner notification.
        $this->defaultCookies = [];
        $this->withHeaders(['User-Agent' => $braveUa])
            ->getJson('/api/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'session_hijack_detected')
            ->assertJsonPath('error.reason', 'device_cookie_absent');
        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id, 'type' => 'session_hijack_detected', 'severity' => 'critical',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id, 'type' => 'session_hijack_detected',
        ]);
        // The copy was not bound: device hash unchanged, no re-mint.
        $this->assertSame($boundHash, session('auth_device_hash'));

        // Original session persists untouched.
        $this->defaultCookies = [];
        $this->withCookie(SessionBinding::DEVICE_COOKIE, $device->getValue())
            ->withHeaders(['User-Agent' => $edgeUa])
            ->getJson('/api/auth/me')->assertOk();
    }

    public function test_active_sessions_overview_count_matches_sessions_tab(): void
    {
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_security');
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        $lifetime = (int) config('session.lifetime', 120);
        $rows = [
            // Guest session (e.g. /csrf-cookie): never counted.
            ['id' => 'guest-active', 'user_id' => null, 'last_activity' => time()],
            // Authenticated + active: counted.
            ['id' => 'student-active', 'user_id' => $student->id, 'last_activity' => time()],
            // Authenticated but expired: not counted, not listed.
            ['id' => 'student-expired', 'user_id' => $student->id, 'last_activity' => time() - ($lifetime + 5) * 60],
            // Root session: root-only visibility (X-2) in both places.
            ['id' => 'root-active', 'user_id' => $root->id, 'last_activity' => time()],
        ];
        foreach ($rows as $row) {
            DB::table('sessions')->insert($row + [
                'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => '',
            ]);
        }

        $overview = $this->actingAs($admin)->getJson('/api/admin/security/overview')->assertOk();
        $tab = $this->actingAs($admin)->getJson('/api/admin/security/sessions')->assertOk();
        $this->assertSame(1, $overview->json('security.active_sessions'));
        $this->assertSame(
            $overview->json('security.active_sessions'),
            $tab->json('meta.total'),
        );

        $rootOverview = $this->actingAs($root)->getJson('/api/admin/security/overview')->assertOk();
        $rootTab = $this->actingAs($root)->getJson('/api/admin/security/sessions')->assertOk();
        $this->assertSame(2, $rootOverview->json('security.active_sessions'));
        $this->assertSame(
            $rootOverview->json('security.active_sessions'),
            $rootTab->json('meta.total'),
        );
    }

    public function test_my_conversations_scoped_to_caller_even_for_staff(): void
    {
        $student = $this->makeUser();
        $staff = $this->makeUser('admin');
        $this->grant($staff, 'manage_support');
        $theirs = SupportConversation::create([
            'user_id' => $student->id, 'subject' => 'Student private thread', 'status' => 'open',
        ]);
        $mine = SupportConversation::create([
            'user_id' => $staff->id, 'subject' => 'Staff own thread', 'status' => 'open',
        ]);

        $list = $this->actingAs($staff)->getJson('/api/support/conversations?scope=mine')
            ->assertOk()->json('data');
        $this->assertSame([$mine->id], collect($list)->pluck('id')->all());

        // Default (no scope) is also mine-only now.
        $list = $this->actingAs($staff)->getJson('/api/support/conversations')
            ->assertOk()->json('data');
        $this->assertSame([$mine->id], collect($list)->pluck('id')->all());

        // Explicit scope=all works for manage_support, not for students.
        $all = $this->actingAs($staff)->getJson('/api/support/conversations?scope=all')
            ->assertOk()->json('data');
        $this->assertContains($theirs->id, collect($all)->pluck('id')->all());
        $studentAll = $this->actingAs($student)->getJson('/api/support/conversations?scope=all')
            ->assertOk()->json('data');
        $this->assertSame([$theirs->id], collect($studentAll)->pluck('id')->all());
    }

    public function test_message_attachment_serialized_and_polling_marks_read(): void
    {
        $student = $this->makeUser();
        $staff = $this->makeUser('admin');
        $this->grant($staff, 'manage_support');
        $conv = SupportConversation::create([
            'user_id' => $student->id, 'subject' => 'Screenshot', 'status' => 'open',
        ]);
        $attachment = Attachment::create([
            'user_id' => $student->id, 'purpose' => 'support',
            'r2_key' => 'support/1/shot.png', 'content_type' => 'image/png',
            'size_bytes' => 1234, 'status' => 'verified', 'original_name' => 'shot.png',
        ]);
        SupportMessage::create([
            'conversation_id' => $conv->id, 'sender_id' => $student->id,
            'body' => '', 'attachment_id' => $attachment->id,
        ]);

        $poll = $this->actingAs($staff)
            ->getJson("/api/support/conversations/{$conv->id}/messages?since_id=0")
            ->assertOk();
        $poll->assertJsonPath('data.0.attachment.content_type', 'image/png');
        $poll->assertJsonPath('data.0.attachment.original_name', 'shot.png');
        $this->assertArrayHasKey('download_url', $poll->json('data.0.attachment'));
        // Polling marked the student's message read for staff.
        $this->assertNotNull(SupportMessage::first()->read_at);
    }

    public function test_catalog_tree_counts_roll_up_and_empty_track_is_zero(): void
    {
        $taxonomy = $this->makeCatalog();
        $this->makeQuestion($taxonomy['subject']);
        // A second, empty track (the ICAB case).
        DB::table('tracks')->insert([
            'name_en' => 'ICAB', 'name_bn' => 'ICAB', 'slug' => 'icab-empty',
            'is_active' => true, 'sort_order' => 99,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $tree = $this->getJson('/api/catalog/tree')->assertOk()->json('data');
        $bySlug = collect($tree)->keyBy('slug');
        $this->assertSame(0, $bySlug['icab-empty']['questions_count']);
        $filled = collect($tree)->first(fn ($t) => $t['questions_count'] > 0);
        $this->assertNotNull($filled);
        $this->assertSame(
            $filled['questions_count'],
            collect($filled['levels'])->sum('questions_count'),
        );
    }

    public function test_analytics_answered_excludes_skipped(): void
    {
        $user = $this->makeUser();
        $taxonomy = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($taxonomy['subject']);
        ['question' => $question2] = $this->makeQuestion($taxonomy['subject']);
        $attemptId = DB::table('exam_attempts')->insertGetId([
            'user_id' => $user->id, 'mode' => 'exam', 'status' => 'graded',
            'score' => 1, 'max_score' => 2, 'correct_count' => 1, 'wrong_count' => 0,
            'skipped_count' => 1, 'started_at' => now()->subDays(20), 'deadline_at' => now()->subDays(20)->addHour(),
            'submitted_at' => now()->subDays(20),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('attempt_questions')->insert([
            ['attempt_id' => $attemptId, 'question_id' => $question->id,
                'position' => 1, 'option_order' => '[]', 'is_correct' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['attempt_id' => $attemptId, 'question_id' => $question2->id,
                'position' => 2, 'option_order' => '[]', 'is_correct' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $analytics = $this->actingAs($user)->getJson('/api/analytics/summary')
            ->assertOk()->json('analytics');
        $subject = collect($analytics['by_subject'])->first();
        $this->assertSame(1, $subject['answered_total']);
        $this->assertSame(1, $subject['skipped_total']);
        $this->assertEquals(100.0, $subject['accuracy_percent']);
        // Chart data exists even though the exam is 20 days old.
        $this->assertNotEmpty($analytics['daily_recent']);
    }

    public function test_audit_auth_login_deduped_within_a_minute(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password1234',
        ])->assertOk();
        $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password1234',
        ])->assertOk();
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'auth.login')->where('subject_id', $user->id)->count());
    }

    public function test_favourites_ids_only_returns_all_ids(): void
    {
        $user = $this->makeUser();
        $taxonomy = $this->makeCatalog();
        ['question' => $q1] = $this->makeQuestion($taxonomy['subject']);
        ['question' => $q2] = $this->makeQuestion($taxonomy['subject']);
        foreach ([$q1, $q2] as $q) {
            DB::table('favourites')->insert([
                'user_id' => $user->id, 'question_id' => $q->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $ids = $this->actingAs($user)->getJson('/api/favourites?ids_only=1')
            ->assertOk()->json('question_ids');
        $this->assertEqualsCanonicalizing([$q1->id, $q2->id], $ids);
    }
}
