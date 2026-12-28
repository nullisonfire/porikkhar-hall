<?php
namespace Tests\Feature;

use App\Models\Exam;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * QA P0 (upgrade-qa.md §3): S-06, S-07, route×permission sweep,
 * concurrency simulations, ops P0 (reseed/backup/queue/migrations).
 *
 * True parallel races need MySQL row locks; SQLite serializes writers, so
 * concurrency cases here simulate the interleavings sequentially through
 * the same transactional code paths (lockForUpdate + unique constraints).
 * MySQL CI should additionally run them with parallel processes.
 */
class QaP0Test extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }

    /** S-06: Google link to unverified local account kills its password+sessions. */
    public function test_s06_google_link_requires_verified_local_email(): void
    {
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'secret']);
        $victim = $this->makeUser('student', 'active', 'attacker-known-1');
        $victim->forceFill(['email_verified_at' => null])->save();
        DB::table('sessions')->insert(['id' => 'attacker-sess', 'user_id' => $victim->id,
            'payload' => 'x', 'last_activity' => time()]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at'], 200),
            'openidconnect.googleapis.com/*' => Http::response([
                'sub' => 'google-sub-1', 'email' => $victim->email,
                'email_verified' => true, 'name' => 'Victim',
            ], 200),
        ]);

        $this->withSession(['google_oauth' => ['state' => 'state123', 'verifier' => 'verifier']])
            ->get('/api/auth/google/callback?code=abc&state=state123')
            ->assertRedirect();

        $fresh = $victim->fresh();
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertFalse(Hash::check('attacker-known-1', (string) $fresh->password),
            'Pre-registered password must be invalidated on Google link');
        $this->assertSame(0, DB::table('sessions')->where('id', 'attacker-sess')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.google_login']);
    }

    /** S-07: per-email+IP throttle; different email same IP not mass-locked. */
    public function test_s07_login_throttle_per_email_and_ip(): void
    {
        $user = $this->makeUser('student', 'active', 'correct-password');
        $other = $this->makeUser('student', 'active', 'correct-password');

        $statuses = [];
        for ($i = 0; $i < 8; $i++) {
            $statuses[] = $this->postJson('/api/auth/login',
                ['email' => $user->email, 'password' => 'wrong-password'])->status();
        }
        $this->assertContains(429, $statuses, 'Repeated failures for one email+IP must throttle');

        // Classmate behind same NAT IP with a different email can still log in.
        $this->postJson('/api/auth/login', ['email' => $other->email, 'password' => 'correct-password'])
            ->assertOk();
    }

    /** Route×permission sweep: every /admin/* route denies student+ungranted. */
    public function test_route_permission_matrix_sweep(): void
    {
        $student = $this->makeUser();
        $bareAdmin = $this->makeUser('admin');
        $root = $this->makeUser('root');

        $adminRoutes = collect(Route::getRoutes())->filter(function ($route) {
            return str_starts_with($route->uri(), 'api/admin/');
        });
        $this->assertGreaterThan(80, $adminRoutes->count());

        foreach ($adminRoutes as $route) {
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $call = fn ($actor) => $this->actingAs($actor)->call($method, $uri, [], [], [],
                    ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{}');
                $asStudent = $call($student);
                $this->assertContains($asStudent->status(), [403, 404, 422],
                    "{$method} {$uri} as student returned {$asStudent->status()}");
                $this->assertNotSame(200, $asStudent->status(), "{$method} {$uri} leaked to student");
                $asBare = $call($bareAdmin);
                $this->assertNotSame(200, $asBare->status(), "{$method} {$uri} leaked to ungranted admin");
                if ($method === 'GET') {
                    $asRoot = $call($root);
                    $this->assertNotSame(403, $asRoot->status(), "GET {$uri} denied to root");
                    $this->assertNotSame(500, $asRoot->status(), "GET {$uri} 500 for root");
                }
            }
        }
    }

    /** Concurrency simulation: voucher cap=1, two redeemers, exactly one wins. */
    public function test_voucher_cap_boundary_concurrent_redeem(): void
    {
        $plan = $this->makePlan(500, 45);
        $this->makeVoucher('CAP-ONE-CODE', 'access', ['plan_id' => $plan->id, 'max_redemptions' => 1]);
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->actingAs($a)->postJson('/api/vouchers/redeem', ['code' => 'CAP-ONE-CODE'])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($b)->postJson('/api/vouchers/redeem',
            ['code' => 'CAP-ONE-CODE']), 422, 'voucher_invalid');
        $this->assertSame(1, DB::table('voucher_redemptions')->count());
    }

    /** Concurrency simulation: double submit grades once, same score. */
    public function test_concurrent_submit_single_grade(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $student = $this->makeUser();
        $attemptId = $this->actingAs($student)->postJson('/api/exams/attempts',
            ['subject_id' => $subject->id, 'question_count' => 1])->assertCreated()->json('attempt.id');
        $first = $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit",
            ['idempotency_key' => 'key-1'])->assertOk()->json('attempt');
        $second = $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit",
            ['idempotency_key' => 'key-1'])->assertOk()->json('attempt');
        $this->assertSame($first['score'], $second['score']);
        $this->assertSame('graded', $second['status']);
        // Same key on a different attempt conflicts (per-user scope, S-37).
        $attempt2 = $this->actingAs($student)->postJson('/api/exams/attempts',
            ['subject_id' => $subject->id, 'question_count' => 1])->assertCreated()->json('attempt.id');
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attempt2}/submit",
            ['idempotency_key' => 'key-1'])->assertStatus(409);
    }

    /** Ops P0: re-seed never overwrites admin-edited catalog/plans. */
    public function test_reseed_does_not_overwrite_edited_plan_or_track(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $plan = SubscriptionPlan::query()->where('slug', 'monthly')->firstOrFail();
        $plan->forceFill(['price' => 999, 'name_en' => 'Edited Monthly'])->save();
        $track = Track::query()->firstOrFail();
        $track->forceFill(['name_en' => 'Edited Track', 'is_active' => false])->save();

        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        $this->assertSame(999.0, (float) $plan->fresh()->price);
        $this->assertSame('Edited Monthly', $plan->fresh()->name_en);
        $this->assertSame('Edited Track', $track->fresh()->name_en);
        $this->assertFalse((bool) $track->fresh()->is_active);
    }

    /** Ops P0: backup encrypted at rest, decryptable, checksum is plaintext. */
    public function test_backup_encrypted_at_rest_and_restorable(): void
    {
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_backups');
        $backup = $this->actingAs($admin)->postJson('/api/admin/backups', [])
            ->assertCreated()->json('backup');
        $this->assertSame('completed', $backup['status']);
        $this->assertStringEndsWith('.sql.enc', $backup['filename']);

        $path = \Illuminate\Support\Facades\Storage::disk('local')
            ->path('backups/'.$backup['filename']);
        $cipher = (string) file_get_contents($path);
        $this->assertStringNotContainsString('CREATE TABLE', $cipher);
        $plain = BackupService::decryptContents($cipher);
        $this->assertStringContainsString('CREATE TABLE', $plain);
        $this->assertSame(hash('sha256', $plain), $backup['checksum']);

        // Download decrypts on the fly.
        $download = $this->actingAs($admin)->get("/api/admin/backups/{$backup['id']}/download");
        $download->assertOk();
        $this->assertStringContainsString('CREATE TABLE', $download->getContent());
    }

    /** Ops P0: migration files unique; scheduler queue guard + heartbeat. */
    public function test_migrations_unique_and_queue_guard_scheduled(): void
    {
        $files = glob(database_path('migrations/*.php'));
        $prefixes = array_map(fn ($f) => substr(basename($f), 0, 17), $files);
        $this->assertSame(count($prefixes), count(array_unique($prefixes)), 'Duplicate migration timestamps');
        $names = array_map(fn ($f) => basename($f), $files);
        $this->assertSame(count($names), count(array_unique($names)));

        \Illuminate\Support\Facades\Artisan::call('schedule:list');
        $out = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('--memory=128', $out);
        $this->assertStringContainsString('queue-heartbeat', $out);

        (new \App\Jobs\QueueHeartbeatJob)->handle();
        $this->assertNotNull(\Illuminate\Support\Facades\Cache::get('ph.queue.heartbeat_at'));
    }

    /** Mediums: deadline capped at ends_at (S-32); snapshot grading (S-35). */
    public function test_s32_deadline_cap_and_s35_snapshot(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        ['question' => $q, 'options' => $opts] = $this->makeQuestion($subject);
        $this->makeQuestion($subject);
        $student = $this->makeUser();
        $exam = Exam::create([
            'title_en' => 'Cap', 'title_bn' => 'ক্যাপ', 'mode' => 'scheduled',
            'level_id' => $level->id, 'starts_at' => now()->subHour(),
            'ends_at' => now()->addMinutes(5), 'duration_minutes' => 120,
            'question_count' => 2, 'attempt_limit' => 0, 'status' => 'active',
            'leaderboard_enabled' => false, 'negative_marking' => true,
        ]);
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', ['exam_id' => $exam->id])
            ->assertCreated()->json('attempt');
        $this->assertLessThanOrEqual(
            strtotime($exam->ends_at->toIso8601String()) + 2,
            strtotime($attempt['deadline_at']),
        );

        // Snapshot: edit question after grading; result unchanged.
        $practice = $this->makeUser();
        $pid = $this->actingAs($practice)->postJson('/api/exams/attempts',
            ['subject_id' => $subject->id, 'question_count' => 2])->assertCreated()->json('attempt.id');
        $graded = $this->actingAs($practice)->postJson("/api/exams/attempts/{$pid}/submit", [])
            ->assertOk()->json('attempt');
        $q->forceFill(['marks' => 99])->save();
        DB::table('question_options')->where('question_id', $q->id)->update(['is_correct' => false]);
        $again = $this->actingAs($practice)->getJson("/api/exams/attempts/{$pid}")->assertOk()->json('attempt');
        $this->assertSame($graded['score'], $again['score']);
        $this->assertSame($graded['max_score'], $again['max_score']);
    }
}
