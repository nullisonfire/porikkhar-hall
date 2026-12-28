<?php
namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Attachment;
use App\Models\Exam;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/** Regression/proof tests for upgrade-security.md + reaudit (per-ID). */
class SecurityHardeningTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }

    private function adminWith(array $keys) { $a = $this->makeUser('admin'); foreach ($keys as $k) $this->grant($a, $k); return $a; }

    /** S-01 free plan cannot be claimed twice. */
    public function test_s01_free_plan_second_claim_rejected_expiry_unchanged(): void
    {
        $plan = $this->makePlan(0, 30);
        $user = $this->makeUser();
        $this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id])->assertCreated();
        $expiry = DB::table('subscriptions')->where('user_id', $user->id)->value('expires_at');
        $this->assertNotNull($expiry);
        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id]),
            422, 'free_plan_already_claimed');
        $this->assertSame($expiry, DB::table('subscriptions')->where('user_id', $user->id)->value('expires_at'));
    }

    /** S-02 session driver example + DB session revocation. */
    public function test_s02_env_example_uses_database_sessions(): void
    {
        $env = file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^SESSION_DRIVER=database$/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^SESSION_DRIVER=cookie$/m', $env);
    }

    /** S-03 manage_permissions cannot self-grant / grant students / unheld / sensitive. */
    public function test_s03_permission_takeover_blocked(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $actor = $this->adminWith(['manage_permissions', 'manage_questions']);
        $otherAdmin = $this->makeUser('admin');
        $student = $this->makeUser();

        $this->actingAs($actor)->putJson("/api/admin/users/{$actor->id}/permissions",
            ['permissions' => ['manage_questions']])->assertStatus(422);
        $this->assertErrorEnvelope($this->actingAs($actor)->putJson("/api/admin/users/{$student->id}/permissions",
            ['permissions' => ['manage_questions']]), 422, 'target_not_admin');
        $this->actingAs($actor)->putJson("/api/admin/users/{$otherAdmin->id}/permissions",
            ['permissions' => ['manage_exams']])->assertForbidden(); // unheld
        $this->actingAs($actor)->putJson("/api/admin/users/{$otherAdmin->id}/permissions",
            ['permissions' => ['manage_permissions']])->assertForbidden(); // sensitive
        $this->actingAs($actor)->putJson("/api/admin/users/{$otherAdmin->id}/permissions",
            ['permissions' => ['manage_questions']])->assertOk(); // held, non-sensitive
    }

    /** S-04 demotion strips grants + sessions; student grants are inert. */
    public function test_s04_demotion_strips_grants_and_sessions(): void
    {
        $root = $this->makeUser('root');
        $admin = $this->adminWith(['manage_questions']);
        DB::table('sessions')->insert(['id' => 'admin-session', 'user_id' => $admin->id,
            'payload' => 'x', 'last_activity' => time()]);
        $this->actingAs($admin)->getJson('/api/admin/questions')->assertOk();

        $this->actingAs($root)->patchJson("/api/admin/users/{$admin->id}", ['role' => 'student'])->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('id', 'admin-session')->count());
        $this->assertSame(0, $admin->fresh()->permissions()->count());
        $this->actingAs($admin->fresh())->getJson('/api/admin/questions')->assertForbidden();

        // Even if grant rows exist on a student, they confer nothing.
        $this->grant($admin->fresh(), 'manage_questions');
        $this->actingAs($admin->fresh())->getJson('/api/admin/questions')->assertForbidden();
    }

    /** S-05 password reset revokes all sessions. */
    public function test_s05_reset_revokes_sessions(): void
    {
        $user = $this->makeUser('student', 'active', 'old-password-1');
        DB::table('sessions')->insert(['id' => 'victim-session', 'user_id' => $user->id,
            'payload' => 'x', 'last_activity' => time()]);
        $token = 'reset-token-'.str_repeat('a', 40);
        DB::table('password_reset_tokens')->insert(['email' => $user->email,
            'token' => hash('sha256', $token), 'created_at' => now()]);
        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email, 'token' => $token,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('id', 'victim-session')->count());
        // Token single-use.
        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email, 'token' => $token,
            'password' => 'another-pass-1', 'password_confirmation' => 'another-pass-1',
        ])->assertStatus(422);
    }

    /** S-08 duplicate registration is indistinguishable from new. */
    public function test_s08_register_duplicate_generic(): void
    {
        $existing = $this->makeUser();
        $dup = $this->postJson('/api/auth/register', [
            'name' => 'Copy Cat', 'email' => $existing->email,
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ]);
        $new = $this->postJson('/api/auth/register', [
            'name' => 'Fresh Face', 'email' => 'fresh-'.uniqid().'@example.com',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ]);
        $dup->assertCreated();
        $new->assertCreated();
        $this->assertSame($new->json(), $dup->json());
        $this->assertStringNotContainsString('already been taken', $dup->getContent());
    }

    /** S-09/S-10/S-11 scheduled exam: abandon counts, filters ignored, review withheld. */
    public function test_s09_s10_s11_scheduled_exam_integrity(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        ['question' => $q1, 'options' => $o1] = $this->makeQuestion($subject);
        $this->makeQuestion($subject);
        $student = $this->makeUser();
        $exam = Exam::create([
            'title_en' => 'Model', 'title_bn' => 'মডেল', 'mode' => 'scheduled',
            'level_id' => $level->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(),
            'duration_minutes' => 30, 'question_count' => 2, 'attempt_limit' => 1,
            'leaderboard_enabled' => true, 'status' => 'active', 'negative_marking' => true,
        ]);

        // Client filters cannot shrink the pool to 1 easy question.
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'exam_id' => $exam->id, 'subject_id' => 999999, 'difficulty' => 'hard', 'question_count' => 1,
        ])->assertCreated()->json('attempt');
        $this->assertSame(2, $attempt['question_count']);

        // Practice-check never reveals in scheduled mode.
        $qid = $attempt['questions'][0]['id'];
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attempt['id']}/practice-check",
            ['question_id' => $qid])->assertForbidden();

        // Abandon consumes the single attempt.
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attempt['id']}/abandon", [])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/exams/attempts',
            ['exam_id' => $exam->id]), 422, 'attempt_limit_reached');

        // Graded in-window: score shown, answers withheld.
        $student2 = $this->makeUser();
        $a2 = $this->actingAs($student2)->postJson('/api/exams/attempts', ['exam_id' => $exam->id])
            ->assertCreated()->json('attempt.id');
        $graded = $this->actingAs($student2)->postJson("/api/exams/attempts/{$a2}/submit", [])->assertOk();
        $graded->assertJsonPath('attempt.review_available', false);
        $this->assertNoKeysRecursive($graded->json('attempt.questions'),
            ['is_correct', 'correct_option_ids', 'explanation_en', 'correct_numeric_answer']);
        // After window ends review appears.
        $exam->forceFill(['ends_at' => now()->subMinute()])->save();
        $review = $this->actingAs($student2)->getJson("/api/exams/attempts/{$a2}")->assertOk();
        $review->assertJsonPath('attempt.review_available', true);
        $this->assertArrayHasKey('correct_option_ids', $review->json('attempt.questions.0'));
    }

    /** S-12 favourites/report cannot probe subscription/draft questions. */
    public function test_s12_favourites_report_entitlement(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $paid] = $this->makeQuestion($subject, ['access_scope' => 'subscription']);
        ['question' => $draft] = $this->makeQuestion($subject, ['status' => 'draft']);
        ['question' => $free] = $this->makeQuestion($subject);
        $student = $this->makeUser();
        foreach ([$paid->id, $draft->id, 999999] as $qid) {
            $this->actingAs($student)->postJson('/api/favourites', ['question_id' => $qid])->assertNotFound();
            $this->actingAs($student)->postJson("/api/questions/{$qid}/report", ['reason' => 'wrong answer'])
                ->assertNotFound();
        }
        $this->actingAs($student)->postJson('/api/favourites', ['question_id' => $free->id])->assertCreated();
    }

    /** S-13/S-14 double approval + TxID canonicalisation + rejected reuse. */
    public function test_s13_s14_payment_claims(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $admin = $this->adminWith(['approve_payments', 'reject_payments']);

        $order = $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $p1 = $this->actingAs($student)->postJson("/api/orders/{$order['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-ABC-123', 'amount' => 500,
            'sender_number' => '01700000000',
        ])->assertCreated()->json('payment');
        // Canonical variant collides.
        $this->actingAs($student)->postJson("/api/orders/{$order['public_code']}/payments", [
            'method' => 'nagad', 'transaction_id' => 'txn abc 123', 'amount' => 500,
        ])->assertStatus(422)->assertJsonPath('error.code', 'duplicate_transaction');
        $p2 = $this->actingAs($student)->postJson("/api/orders/{$order['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-XYZ-999', 'amount' => 500,
        ])->assertCreated()->json('payment');

        $this->actingAs($admin)->postJson("/api/admin/payments/{$p1['id']}/approve", [])->assertOk();
        $expiry = DB::table('subscriptions')->where('user_id', $student->id)->value('expires_at');
        // Second payment on settled order cannot grant again.
        $this->actingAs($admin)->postJson("/api/admin/payments/{$p2['id']}/approve", [])->assertStatus(422);
        $this->assertSame($expiry, DB::table('subscriptions')->where('user_id', $student->id)->value('expires_at'));

        // Rejected TxID can be resubmitted (claim released).
        $student2 = $this->makeUser();
        $order2 = $this->actingAs($student2)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $p3 = $this->actingAs($student2)->postJson("/api/orders/{$order2['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-REJ-1', 'amount' => 500,
        ])->assertCreated()->json('payment');
        $this->actingAs($admin)->postJson("/api/admin/payments/{$p3['id']}/reject",
            ['reason' => 'Not found in statement'])->assertOk();
        $this->actingAs($student2)->postJson("/api/orders/{$order2['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'txnrej1', 'amount' => 500,
        ])->assertCreated();
    }

    /** S-15 voucher reservation released on order cancel; creator cannot redeem. */
    public function test_s15_s20_voucher_reservation_and_creator_block(): void
    {
        $plan = $this->makePlan(500, 30);
        $creator = $this->adminWith(['manage_vouchers']);
        $voucher = $this->makeVoucher('DISCOUNT-CODE-1', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10, 'created_by' => $creator->id,
        ]);
        $student = $this->makeUser();
        $order = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-CODE-1',
        ])->assertCreated()->json('order');
        $this->assertSame(450.0, (float) $order['total_amount']);
        $this->actingAs($student)->postJson("/api/orders/{$order['public_code']}/cancel", [])->assertOk();
        $this->assertSame('released', DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->value('status'));
        // Same student can use it again after release.
        $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-CODE-1',
        ])->assertCreated();
        // Creator cannot redeem own voucher.
        $this->actingAs($creator)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-CODE-1',
        ])->assertStatus(422)->assertJsonPath('error.code', 'voucher_invalid');
    }

    /** S-17/S-16 upload purpose permission + download IDOR. */
    public function test_s16_s17_upload_purpose_and_download_idor(): void
    {
        $student = $this->makeUser();
        // question_image requires manage_questions (checked before R2 config).
        $this->actingAs($student)->postJson('/api/uploads/presign', [
            'purpose' => 'question_image', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertForbidden();
        $this->actingAs($student)->postJson('/api/uploads/presign', [
            'purpose' => 'branding', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertForbidden();

        $other = $this->makeUser();
        $att = Attachment::create(['user_id' => $other->id, 'purpose' => 'payment_receipt',
            'r2_key' => 'payment_receipt/'.$other->id.'/x.png', 'content_type' => 'image/png',
            'size_bytes' => 10, 'status' => 'verified']);
        $this->actingAs($student)->getJson("/api/uploads/{$att->id}/download-url")->assertNotFound();
        $this->actingAs($student)->deleteJson("/api/uploads/{$att->id}")->assertNotFound();
    }

    /** S-18 settings secret read-back blocked; S-19 targeted announcement hidden publicly. */
    public function test_s18_s19_settings_and_announcement_leak(): void
    {
        DB::table('system_settings')->insert(['key' => 'smtp.password',
            'value' => json_encode(['value' => 'hunter2']), 'created_at' => now(), 'updated_at' => now()]);
        $admin = $this->adminWith(['manage_settings']);
        $list = $this->actingAs($admin)->getJson('/api/admin/settings')->assertOk();
        $this->assertStringNotContainsString('hunter2', $list->getContent());
        $this->actingAs($admin)->getJson('/api/admin/settings/smtp.password')->assertOk()
            ->assertJsonPath('value', '[redacted]');

        Announcement::create(['title_en' => 'Secret admin note', 'title_bn' => 'গোপন',
            'body_en' => 'B', 'body_bn' => 'বি', 'is_active' => true,
            'published_at' => now()->subHour(), 'target_type' => 'role', 'target_role' => 'admin']);
        Announcement::create(['title_en' => 'Public note', 'title_bn' => 'প্রকাশ্য',
            'body_en' => 'B', 'body_bn' => 'বি', 'is_active' => true,
            'published_at' => now()->subHour(), 'target_type' => 'all']);
        $public = $this->getJson('/api/catalog/announcements')->assertOk();
        $titles = collect($public->json('data'))->pluck('title_en')->all();
        $this->assertContains('Public note', $titles);
        $this->assertNotContains('Secret admin note', $titles);
    }

    /** S-20 payment account audit masked; S-21 final root protected. */
    public function test_s20_s21_payment_account_audit_and_final_root(): void
    {
        $admin = $this->adminWith(['manage_payment_accounts']);
        $account = $this->actingAs($admin)->postJson('/api/admin/payment-accounts', [
            'method' => 'bkash', 'name_en' => 'bKash', 'name_bn' => 'বিকাশ',
            'account_number' => '01712345678', 'bank_name' => 'Test Bank',
            'branch' => 'Dhaka', 'routing_number' => '123456789',
        ])->assertCreated()->json('payment_account');
        $this->assertSame('Test Bank', $account['bank_name']);
        $this->assertSame('Dhaka', $account['branch_name']);
        $audit = DB::table('audit_logs')->where('action', 'payment_account.created')->first();
        $this->assertStringNotContainsString('01712345678', (string) $audit->meta);
        $this->assertStringContainsString('5678', (string) $audit->meta);

        $root = $this->makeUser('root');
        $root2 = $this->makeUser('root');
        // One root may demote another; the remaining final root then cannot
        // be demoted by a non-root or by itself (final-root guard behind).
        $this->actingAs($root)->patchJson("/api/admin/users/{$root2->id}", ['role' => 'admin'])->assertOk();
        $this->actingAs($root2->fresh())->patchJson("/api/admin/users/{$root->id}", ['role' => 'admin'])
            ->assertForbidden();
        $this->actingAs($root)->patchJson("/api/admin/users/{$root->id}", ['role' => 'admin'])
            ->assertStatus(422)->assertJsonPath('error.code', 'self_change_forbidden');
        $this->assertSame('root', $root->fresh()->role);
    }

    /** Slice C: platform reset root-only typed confirmation, users preserved. */
    public function test_platform_reset_root_only_scoped(): void
    {
        $root = $this->makeUser('root');
        $admin = $this->adminWith(['manage_security']);
        $student = $this->makeUser();
        DB::table('notifications')->insert(['user_id' => $student->id, 'type' => 'x',
            'title_en' => 'Hi', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($admin)->postJson('/api/admin/platform/reset',
            ['confirmation' => 'RESET', 'scopes' => ['notifications']])->assertForbidden();
        $this->actingAs($root)->postJson('/api/admin/platform/reset',
            ['confirmation' => 'reset', 'scopes' => ['notifications']])->assertStatus(422);
        $this->actingAs($root)->postJson('/api/admin/platform/reset',
            ['confirmation' => 'RESET', 'scopes' => ['users']])->assertStatus(422);
        $this->actingAs($root)->postJson('/api/admin/platform/reset',
            ['confirmation' => 'RESET', 'scopes' => ['notifications']])->assertOk();
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertNotNull(User::query()->find($root->id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'platform.reset']);
    }

    /** Slice C fields: plan promo/descriptions, profile avatar/prefs, question image_url. */
    public function test_slice_c_contract_fields(): void
    {
        $admin = $this->adminWith(['manage_plans', 'manage_questions']);
        $plan = $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'Promo', 'name_bn' => 'প্রোমো', 'price' => 500, 'promo_price' => 399,
            'duration_days' => 30, 'description_en' => 'Desc', 'description_bn' => 'বিবরণ',
        ])->assertCreated()->json('plan');
        $this->assertSame(399.0, (float) $plan['promo_price']);
        $student = $this->makeUser();
        $order = $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan['id']])
            ->assertCreated()->json('order');
        $this->assertSame(399.0, (float) $order['total_amount']);

        $att = Attachment::create(['user_id' => $student->id, 'purpose' => 'avatar',
            'r2_key' => 'avatar/'.$student->id.'/a.png', 'content_type' => 'image/png',
            'size_bytes' => 10, 'status' => 'verified']);
        $this->actingAs($student)->patchJson('/api/profile', [
            'avatar_attachment_id' => $att->id,
            'email_preferences' => ['marketing' => false, 'expiry' => true],
        ])->assertOk()->assertJsonPath('user.avatar_attachment_id', $att->id)
            ->assertJsonPath('user.email_preferences.marketing', false);
        // Foreign avatar rejected.
        $other = $this->makeUser();
        $this->actingAs($other)->patchJson('/api/profile', ['avatar_attachment_id' => $att->id])
            ->assertNotFound();

        ['subject' => $subject] = $this->makeCatalog();
        $q = $this->actingAs($admin)->postJson('/api/admin/questions', [
            'subject_id' => $subject->id, 'body_en' => 'Img?', 'body_bn' => 'ছবি?',
            'image_url' => 'https://example.com/q.png', 'status' => 'active',
            'options' => [['body_en' => 'A', 'is_correct' => true], ['body_en' => 'B', 'is_correct' => false]],
        ])->assertCreated();
        $this->assertSame('https://example.com/q.png', $q->json('data.image_url'));
    }

    /** Headers on errors + audit hash chain. */
    public function test_error_headers_and_audit_hash_chain(): void
    {
        $r = $this->getJson('/api/catalog/subjects/999999');
        $r->assertNotFound();
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('X-Frame-Options', 'DENY');

        $admin = $this->adminWith(['manage_announcements']);
        $this->actingAs($admin)->postJson('/api/admin/announcements', [
            'title_en' => 'A', 'title_bn' => 'অ', 'body_en' => 'B', 'body_bn' => 'বি',
        ])->assertCreated();
        $log = DB::table('audit_logs')->orderByDesc('id')->first();
        $this->assertNotEmpty($log->entry_hash);
    }
}
