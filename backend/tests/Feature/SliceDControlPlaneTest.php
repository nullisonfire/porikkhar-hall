<?php
namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use App\Jobs\ProcessAiImportJob;
use App\Models\Announcement;
use App\Models\ContactMessage;
use App\Models\FeatureFlag;
use App\Models\Policy;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/** Slice D control surfaces + SaaS P0/P1 proof tests. */
class SliceDControlPlaneTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }

    private function adminWith(array $keys) { $a = $this->makeUser('admin'); foreach ($keys as $k) $this->grant($a, $k); return $a; }

    public function test_public_site_flags_policies_and_catalog_detail_counts(): void
    {
        ['level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $this->makeQuestion($subject, ['chapter_id' => $chapter->id]);
        $this->makeQuestion($subject, ['access_scope' => 'subscription']);

        $site = $this->getJson('/api/site')->assertOk();
        $site->assertJsonPath('site.name_en', 'Porikkhar Hall');
        $this->assertNotEmpty($site->json('content_blocks'));
        $this->assertContains('terms', collect($site->json('policies'))->pluck('kind')->all());

        $flags = $this->getJson('/api/feature-flags')->assertOk()->json('flags');
        $this->assertTrue($flags['registration']);
        $this->assertFalse($flags['ai_import'] ?? false);

        $this->getJson('/api/policies/terms')->assertOk()->assertJsonPath('policy.kind', 'terms');
        $this->getJson('/api/catalog/subjects/'.$subject->id)->assertOk()
            ->assertJsonPath('data.counts.questions_count', 2)
            ->assertJsonPath('data.counts.free_questions_count', 1);
        $this->getJson('/api/catalog/levels/'.$level->id)->assertOk()
            ->assertJsonPath('data.counts.subjects_count', 1);
        $this->getJson('/api/catalog/subjects/999999')->assertNotFound();
    }

    public function test_public_site_exposes_turnstile_site_key_never_secret(): void
    {
        // Unconfigured: null key, not required — forms work without widget.
        $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('turnstile_site_key', null)
            ->assertJsonPath('turnstile_required', false);
        $this->getJson('/api/public/settings')->assertOk()
            ->assertJsonPath('turnstile_site_key', null);

        config([
            'services.turnstile.site_key' => 'public-site-key-123',
            'services.turnstile.secret' => 'super-secret-value',
            'services.turnstile.secret_key' => 'super-secret-value',
        ]);
        $res = $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('turnstile_site_key', 'public-site-key-123')
            ->assertJsonPath('turnstile_required', true);
        $this->assertStringNotContainsString('super-secret-value', $res->getContent());

        // Secret set but site key missing: required=true, key null, so the
        // SPA shows a clear configuration error instead of silent failure.
        config(['services.turnstile.site_key' => '  ']);
        $this->getJson('/api/site')->assertOk()
            ->assertJsonPath('turnstile_site_key', null)
            ->assertJsonPath('turnstile_required', true);
    }

    public function test_contact_persist_admin_inbox_reply_and_permission_denial(): void
    {
        $this->postJson('/api/contact', [
            'name' => 'Rahim', 'email' => 'rahim@example.com',
            'subject' => 'Help needed', 'body' => 'I cannot log in to my account.',
        ])->assertCreated();
        $this->assertDatabaseHas('contact_messages', ['email' => 'rahim@example.com', 'status' => 'new']);
        $id = ContactMessage::query()->value('id');

        $student = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/contact-messages'), 403, 'forbidden');

        $admin = $this->adminWith(['manage_content']);
        $this->actingAs($admin)->getJson('/api/admin/contact-messages?status=new')->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->actingAs($admin)->getJson("/api/admin/contact-messages/{$id}")->assertOk();
        $this->assertDatabaseHas('contact_messages', ['id' => $id, 'status' => 'read']);
        $this->actingAs($admin)->postJson("/api/admin/contact-messages/{$id}/reply", ['body' => 'Fixed now.'])
            ->assertOk();
        $this->assertDatabaseHas('contact_messages', ['id' => $id, 'status' => 'replied']);
        $this->assertDatabaseHas('email_logs', ['to_email' => 'rahim@example.com']);
    }

    public function test_maintenance_gate_bilingual_admin_bypass_and_permission(): void
    {
        $student = $this->makeUser();
        $bare = $this->makeUser('admin');
        $this->assertErrorEnvelope($this->actingAs($bare)->putJson('/api/admin/maintenance', ['enabled' => true]), 403, 'forbidden');

        $admin = $this->adminWith(['manage_maintenance']);
        $this->actingAs($admin)->putJson('/api/admin/maintenance', [
            'enabled' => true, 'message_en' => 'Back soon', 'message_bn' => 'শীঘ্রই ফিরছি',
        ])->assertOk()->assertJsonPath('maintenance.active', true);

        // Student + guest blocked with bilingual message; site/login reachable.
        $blocked = $this->actingAs($student)->getJson('/api/dashboard');
        $blocked->assertStatus(503)->assertJsonPath('error.code', 'maintenance_mode')
            ->assertJsonPath('error.message_en', 'Back soon');
        $this->getJson('/api/site')->assertOk();
        // Admin bypasses.
        $this->actingAs($admin)->getJson('/api/admin/maintenance')->assertOk();

        $this->actingAs($admin)->putJson('/api/admin/maintenance', ['enabled' => false])->assertOk();
        $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
    }

    public function test_policy_acceptance_gate_and_admin_crud(): void
    {
        $student = $this->makeUser();
        $admin = $this->adminWith(['manage_policies']);
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/policies'), 403, 'forbidden');

        $created = $this->actingAs($admin)->postJson('/api/admin/policies', [
            'kind' => 'terms', 'title_en' => 'Terms v2', 'title_bn' => 'শর্তাবলি',
            'body_en' => 'New terms', 'body_bn' => 'নতুন শর্ত', 'requires_acceptance' => true,
        ])->assertCreated();
        $pid = $created->json('policy.id') ?? $created->json('data.id');
        $this->actingAs($admin)->postJson("/api/admin/policies/{$pid}/publish", [])->assertOk();
        app(SettingsService::class)->forget();
        \App\Http\Middleware\PolicyGate::forgetCache();

        // Student blocked until acceptance; status/accept reachable.
        $this->actingAs($student)->getJson('/api/dashboard')->assertStatus(403)
            ->assertJsonPath('error.code', 'policy_acceptance_required');
        $status = $this->actingAs($student)->getJson('/api/policies/status')->assertOk();
        $terms = collect($status->json('data'))->firstWhere('kind', 'terms');
        $this->assertFalse($terms['accepted']);
        $this->actingAs($student)->postJson('/api/policies/accept', ['kind' => 'terms'])->assertOk();
        $this->actingAs($student)->getJson('/api/dashboard')->assertOk();

        // Acceptances list with ?policy_id= (Slice C contract).
        $this->actingAs($admin)->getJson("/api/admin/policy-acceptances?policy_id={$pid}")->assertOk()
            ->assertJsonPath('data.0.user_id', $student->id);
        $this->actingAs($admin)->getJson('/api/admin/policy-acceptances')->assertOk();
    }

    public function test_email_center_templates_logs_test_send_and_verification_flow(): void
    {
        $student = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/email/templates'), 403, 'forbidden');
        $admin = $this->adminWith(['manage_email']);

        $this->actingAs($admin)->getJson('/api/admin/email/templates')->assertOk()
            ->assertJsonFragment(['key' => 'welcome']);
        $this->actingAs($admin)->postJson('/api/admin/email/test-send', ['email' => 'qa@example.com'])
            ->assertSuccessful();
        $this->assertDatabaseHas('email_logs', ['to_email' => 'qa@example.com']);
        $this->actingAs($admin)->getJson('/api/admin/email/logs')->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/email/verify-config')->assertOk();

        // Verification: register -> token in email log -> verify -> reuse fails.
        $this->postJson('/api/auth/register', [
            'name' => 'New User', 'email' => 'newuser@example.com',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ])->assertCreated();
        $log = DB::table('email_logs')->where('to_email', 'newuser@example.com')
            ->where('template_key', 'email_verification')->first();
        $this->assertNotNull($log);
        preg_match('/token=([A-Za-z0-9]+)/', (string) $log->body, $m);
        $this->assertNotEmpty($m[1] ?? null);
        $this->postJson('/api/auth/email/verify', ['email' => 'newuser@example.com', 'token' => $m[1]])
            ->assertOk();
        $this->assertNotNull(DB::table('users')->where('email', 'newuser@example.com')->value('email_verified_at'));
        $this->postJson('/api/auth/email/verify', ['email' => 'newuser@example.com', 'token' => $m[1]])
            ->assertStatus(422);
    }

    public function test_site_settings_branding_reflected_and_registration_flag(): void
    {
        $admin = $this->adminWith(['manage_settings']);
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => [
            'site.name_en' => 'My Hall', 'site.primary_color' => '#ff0000',
            'exam.default_question_count' => 3,
        ]])->assertOk();
        $this->getJson('/api/site')->assertOk()->assertJsonPath('site.name_en', 'My Hall')
            ->assertJsonPath('site.primary_color', '#ff0000');
        // Unknown / secret-shaped keys rejected.
        $this->actingAs($admin)->putJson('/api/admin/site-settings', ['settings' => ['evil.key' => 'x']])
            ->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/admin/settings/smtp.password', ['value' => 'hunter2'])
            ->assertStatus(422);

        // Registration flag actually closes registration.
        FeatureFlag::query()->where('key', 'registration')->update(['is_enabled' => false]);
        app(SettingsService::class)->forget();
        $this->postJson('/api/auth/register', [
            'name' => 'Late User', 'email' => 'late@example.com',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ])->assertStatus(403);
        FeatureFlag::query()->where('key', 'registration')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
    }

    public function test_admin_subscriptions_results_exports_and_analytics(): void
    {
        $student = $this->makeUser();
        $plan = $this->makePlan(500, 30);
        $admin = $this->adminWith(['manage_subscriptions', 'view_results', 'view_analytics', 'manage_students']);
        $bare = $this->makeUser('admin');
        $this->assertErrorEnvelope($this->actingAs($bare)->getJson('/api/admin/subscriptions'), 403, 'forbidden');
        $this->assertErrorEnvelope($this->actingAs($bare)->getJson('/api/admin/results'), 403, 'forbidden');

        $sub = $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'plan_id' => $plan->id, 'duration_days' => 30,
        ])->assertCreated()->json('subscription');
        $this->actingAs($admin)->postJson("/api/admin/subscriptions/{$sub['id']}/extend", ['days' => 10])->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/subscriptions/{$sub['id']}/cancel", ['reason' => 'test'])->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/subscriptions?status=cancelled')->assertOk();

        // CSV export with formula-injection guard.
        $evil = $this->makeUser();
        $evil->forceFill(['name' => '=HYPERLINK("http://evil")'])->save();
        $csv = $this->actingAs($admin)->get('/api/admin/exports/users');
        $csv->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $csv->streamedContent());
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/exports/users'), 403, 'forbidden');

        $this->actingAs($admin)->getJson('/api/admin/analytics/deep?days=30')->assertOk()
            ->assertJsonStructure(['analytics' => ['revenue', 'signups', 'attempts']]);
    }

    public function test_security_center_ip_block_hijack_and_session_revoke(): void
    {
        $student = $this->makeUser('student', 'active', 'password1234');
        $admin = $this->adminWith(['manage_security']);
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/security/overview'), 403, 'forbidden');

        // Failed login recorded.
        $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'wrong-password'])
            ->assertStatus(401);
        $this->actingAs($admin)->getJson('/api/admin/security/login-attempts')->assertOk()
            ->assertJsonPath('data.0.success', false);
        $this->actingAs($admin)->getJson('/api/admin/security/overview')->assertOk();

        // IP block (test client IP 127.0.0.1); root bypasses, student blocked.
        $rule = $this->actingAs($admin)->postJson('/api/admin/security/ip-restrictions', [
            'ip_or_cidr' => '127.0.0.1', 'type' => 'block', 'reason' => 'test',
        ])->assertCreated()->json('ip_restriction');
        \App\Http\Middleware\IpRestrictionGate::forgetCache();
        $this->actingAs($student)->getJson('/api/dashboard')->assertStatus(403);
        $root = $this->makeUser('root');
        $this->actingAs($root)->getJson('/api/dashboard')->assertOk();
        $this->actingAs($root)->deleteJson("/api/admin/security/ip-restrictions/{$rule['id']}")->assertOk();
        \App\Http\Middleware\IpRestrictionGate::forgetCache();

        // Hijack report by student revokes other sessions; admin resolves.
        DB::table('sessions')->insert(['id' => 'attacker-session', 'user_id' => $student->id,
            'payload' => 'x', 'last_activity' => time()]);
        $this->actingAs($student)->postJson('/api/security/hijack-reports', ['details' => 'Not me'])
            ->assertCreated();
        $this->assertSame(0, DB::table('sessions')->where('id', 'attacker-session')->count());
        $reportId = DB::table('hijack_reports')->value('id');
        $this->actingAs($admin)->getJson('/api/admin/security/hijack-reports')->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/security/hijack-reports/{$reportId}/resolve",
            ['action' => 'resolve'])->assertOk();

        // Student overview IDOR: foreign incident acknowledge 404.
        $other = $this->makeUser();
        $eventId = DB::table('security_events')->insertGetId([
            'user_id' => $other->id, 'type' => 'test', 'severity' => 'warning',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($student)->postJson("/api/security/incidents/{$eventId}/acknowledge", [])
            ->assertNotFound();
        $this->actingAs($student)->getJson('/api/security/overview')->assertOk();
    }

    public function test_ops_health_cache_backups_failed_jobs_uuid(): void
    {
        $admin = $this->adminWith(['manage_security', 'manage_backups']);
        $student = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($student)->getJson('/api/admin/ops/health'), 403, 'forbidden');
        $health = $this->actingAs($admin)->getJson('/api/admin/ops/health')->assertOk();
        $this->assertArrayHasKey('audit_failures', $health->json());
        $this->assertStringNotContainsString('password', strtolower($health->getContent()));

        $this->actingAs($admin)->postJson('/api/admin/ops/cache/clear', ['scope' => 'settings'])->assertOk();

        $backup = $this->actingAs($admin)->postJson('/api/admin/backups', [])->assertCreated()->json('backup');
        $this->assertContains($backup['status'], ['completed', 'metadata_only']);
        $this->actingAs($admin)->getJson('/api/admin/backups')->assertOk()
            ->assertJsonPath('data.0.id', $backup['id']);

        // Failed jobs use UUID ids (Slice C).
        if (\Illuminate\Support\Facades\Schema::hasTable('failed_jobs')) {
            $uuid = (string) \Illuminate\Support\Str::uuid();
            DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database',
                'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
            $this->actingAs($admin)->getJson('/api/admin/ops/failed-jobs')->assertOk()
                ->assertJsonPath('data.0.id', $uuid);
            $this->actingAs($admin)->deleteJson("/api/admin/ops/failed-jobs/{$uuid}")->assertOk();
        }
    }

    public function test_learning_dashboard_wrong_questions_bank_and_eligible_count(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $q1, 'options' => $o1] = $this->makeQuestion($subject);
        ['question' => $q2] = $this->makeQuestion($subject, ['access_scope' => 'subscription']);
        $student = $this->makeUser();

        // Answer q1 wrong in practice.
        $attemptId = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1,
        ])->assertCreated()->json('attempt.id');
        $wrong = collect($o1)->firstWhere('is_correct', false);
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [['question_id' => $q1->id, 'selected_option_ids' => [$wrong->id]]],
        ])->assertOk();
        // Practice-check reveals after answering.
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/practice-check",
            ['question_id' => $q1->id])->assertOk()->assertJsonPath('is_correct', false);
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit", [])->assertOk();

        $dash = $this->actingAs($student)->getJson('/api/dashboard')->assertOk();
        $this->assertSame(1, $dash->json('dashboard.stats.wrong_questions_count'));

        $wrongList = $this->actingAs($student)->getJson('/api/wrong-questions')->assertOk();
        $this->assertContains($q1->id, collect($wrongList->json('data'))->pluck('id')->all());

        $drill = $this->actingAs($student)->postJson('/api/wrong-questions/drill', [])->assertCreated();
        $this->assertSame(1, $drill->json('attempt.question_count'));
        $this->actingAs($student)->postJson('/api/exams/attempts/'.$drill->json('attempt.id').'/abandon', [])->assertOk();

        // Question bank: entitled only, no answers; subscription q hidden.
        $bank = $this->actingAs($student)->getJson('/api/question-bank')->assertOk();
        $ids = collect($bank->json('data'))->pluck('id')->all();
        $this->assertContains($q1->id, $ids);
        $this->assertNotContains($q2->id, $ids);
        $this->assertNoKeysRecursive($bank->json(), ['is_correct', 'explanation_en', 'numeric_answer']);
        $this->actingAs($student)->getJson("/api/question-bank/{$q2->id}")->assertNotFound();

        // Reveal on demand: entitled answer returned, locked omitted.
        $reveal = $this->actingAs($student)->postJson('/api/question-bank/reveal',
            ['ids' => [$q1->id, $q2->id]])->assertOk();
        $this->assertSame([$q1->id], collect($reveal->json('data'))->pluck('id')->all());
        $correct = collect($o1)->firstWhere('is_correct', true);
        $this->assertContains($correct->id, $reveal->json('data.0.correct_option_ids'));

        $this->actingAs($student)->getJson('/api/exams/eligible-count?subject_id='.$subject->id)
            ->assertOk()->assertJsonPath('eligible_count', 1);
    }

    public function test_ai_import_flag_501_and_human_approve_flow(): void
    {
        ['subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $admin = $this->adminWith(['import_questions']);
        $student = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/admin/questions/ai-import',
            ['subject_id' => $subject->id, 'text' => 'x']), 403, 'forbidden');

        // Flag off by default.
        $this->actingAs($admin)->postJson('/api/admin/questions/ai-import',
            ['subject_id' => $subject->id, 'text' => 'Some source text'])->assertStatus(403);

        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        // No Gemini key -> 501.
        $this->actingAs($admin)->postJson('/api/admin/questions/ai-import',
            ['subject_id' => $subject->id, 'text' => 'Some source text'])
            ->assertStatus(501)->assertJsonPath('error.code', 'ai_not_configured');

        config(['services.gemini.api_key' => 'test-key']);
        Queue::fake(); // async AI import: drive the job explicitly
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([[
                    'body_en' => 'AI question?', 'body_bn' => 'AI প্রশ্ন?',
                    'options' => [
                        ['body_en' => 'Yes', 'body_bn' => 'হ্যাঁ', 'is_correct' => true],
                        ['body_en' => 'No', 'body_bn' => 'না', 'is_correct' => false],
                    ],
                    'explanation_en' => 'Because', 'explanation_bn' => 'কারণ',
                ]])]]]]],
            ], 200),
        ]);
        $import = $this->actingAs($admin)->postJson('/api/admin/questions/ai-import', [
            'subject_id' => $subject->id, 'chapter_id' => $chapter->id, 'text' => 'Source material',
        ])->assertStatus(202)->assertJsonPath('status', 'queued');
        $batchId = $import->json('import_batch.id');
        $this->assertNotNull($batchId);
        (new ProcessAiImportJob($batchId))->handle(app(AiImportController::class));
        $this->actingAs($admin)->getJson("/api/admin/imports/{$batchId}")->assertOk()
            ->assertJsonPath('status', 'pending_review')->assertJsonPath('progress', 100);
        // No questions created until human approval.
        $this->assertSame(0, DB::table('questions')->where('body_en', 'AI question?')->count());
        $this->actingAs($admin)->postJson("/api/admin/imports/{$batchId}/approve", [])->assertOk();
        $this->assertSame(1, DB::table('questions')->where('body_en', 'AI question?')->count());
        $this->assertSame('draft', DB::table('questions')->where('body_en', 'AI question?')->value('status'));
    }

    public function test_scheduler_commands_and_announcement_dismiss(): void
    {
        $student = $this->makeUser();
        $ann = Announcement::create([
            'title_en' => 'Hi', 'title_bn' => 'হাই', 'body_en' => 'B', 'body_bn' => 'বি',
            'is_active' => true, 'published_at' => now()->subHour(), 'target_type' => 'all',
            'display_type' => 'banner', 'is_important' => true,
        ]);
        $this->actingAs($student)->getJson('/api/announcements')->assertOk()
            ->assertJsonPath('data.0.id', $ann->id);
        $this->actingAs($student)->postJson("/api/announcements/{$ann->id}/dismiss", [])->assertOk();
        $list = $this->actingAs($student)->getJson('/api/announcements')->assertOk()->json('data');
        $this->assertNotContains($ann->id, collect($list)->pluck('id')->all());

        $this->assertSame(0, Artisan::call('ph:expire-attempts'));
        $this->assertSame(0, Artisan::call('ph:prune'));
        $this->assertSame(0, Artisan::call('ph:warm-cache'));
        $this->assertSame(0, Artisan::call('ph:subscription-notices'));
        $schedule = Artisan::output();
        Artisan::call('schedule:list');
        $this->assertStringContainsString('ph:expire-attempts', Artisan::output());
    }

    public function test_every_seeded_permission_gates_a_route(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $routes = collect(\Illuminate\Support\Facades\Route::getRoutes())
            ->flatMap(fn ($r) => $r->gatherMiddleware())->implode(' ');
        foreach (DB::table('permissions')->pluck('key') as $key) {
            $inRoutes = str_contains($routes, 'permission:'.$key);
            $inCode = false;
            if (! $inRoutes) {
                // Inline checks (exports per-type, uploads, support assign).
                $grep = shell_exec('grep -rl '.escapeshellarg($key).' '.escapeshellarg(app_path('Http/Controllers')).' 2>/dev/null');
                $inCode = trim((string) $grep) !== '';
            }
            $this->assertTrue($inRoutes || $inCode, "Permission {$key} gates nothing");
        }
    }
}
