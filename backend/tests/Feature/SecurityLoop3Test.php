<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Exam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Security fix loop 3: probe-as-proof tests for verify3 W-1..W-5 plus
 * S-11 (harvesting throttle) and S-14 (TxID sender soft-binding).
 * Each test replays the verifier's bypass shape.
 */
class SecurityLoop3Test extends TestCase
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

    /** W-1: voucher editor cannot self-deal; 100%/self-email root-only. */
    public function test_w1_voucher_editor_self_dealing_blocked(): void
    {
        $root = $this->makeUser('root');
        $editor = $this->adminWith(['manage_vouchers']);
        $plan = $this->makePlan(5000, 365);
        $student = $this->makeUser();

        // Root mints a modest 10% voucher (verify3 probe setup).
        $voucher = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'code' => 'ROOT-TEN-CODE-1', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 10,
        ])->assertCreated()->json('voucher');

        // Probe shape: editor raises to 100% + allowed_email=self.
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['discount_value' => 100])->assertForbidden();
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['allowed_email' => $editor->email])->assertForbidden();
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['allowed_email' => $root->email])->assertForbidden();
        // Scope/type are immutable: no widening an access voucher.
        $this->assertErrorEnvelope($this->actingAs($editor)
            ->patchJson("/api/admin/vouchers/{$voucher['id']}", ['plan_id' => $plan->id]),
            422, 'voucher_scope_immutable');
        $this->assertErrorEnvelope($this->actingAs($editor)
            ->patchJson("/api/admin/vouchers/{$voucher['id']}", ['type' => 'access']),
            422, 'voucher_scope_immutable');

        // A legitimate economics edit works, is step-up/audited
        // before-after, and stamps the editor.
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$voucher['id']}", [
            'discount_value' => 50, 'allowed_email' => $student->email,
            'max_redemptions' => 100,
        ])->assertOk()->assertJsonPath('voucher.updated_by', $editor->id)
            ->assertJsonPath('voucher.discount_value', 50);
        $meta = json_decode((string) DB::table('audit_logs')
            ->where('action', 'voucher.updated')->orderByDesc('id')->value('meta'), true);
        $this->assertEquals(10, $meta['before']['discount_value']);
        $this->assertEquals(50, $meta['after']['discount_value']);
        $this->assertContains('discount_value', $meta['changed_fields']);

        // …but the editor can no longer order with it, even after a
        // second editor touches it (no laundering via last-editor).
        $editor2 = $this->adminWith(['manage_vouchers']);
        $this->actingAs($editor2)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['per_user_limit' => 2])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($editor)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-TEN-CODE-1',
        ]), 422, 'voucher_invalid');
        $this->assertErrorEnvelope($this->actingAs($editor2)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-TEN-CODE-1',
        ]), 422, 'voucher_invalid');

        // The intended student still can.
        $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-TEN-CODE-1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 2500);

        // Access-voucher shape: editor extends caps/window, still
        // cannot redeem it; a student can.
        $access = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'code' => 'ROOT-ACCESS-1', 'type' => 'access', 'plan_id' => $plan->id,
        ])->assertCreated()->json('voucher');
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$access['id']}", [
            'allowed_email' => $editor->email,
        ])->assertForbidden();
        $this->actingAs($editor)->patchJson("/api/admin/vouchers/{$access['id']}", [
            'max_redemptions' => 100, 'expires_at' => now()->addYear()->toIso8601String(),
        ])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($editor)
            ->postJson('/api/vouchers/redeem', ['code' => 'ROOT-ACCESS-1']),
            422, 'voucher_invalid');
        $student2 = $this->makeUser();
        $this->actingAs($student2)->postJson('/api/vouchers/redeem', ['code' => 'ROOT-ACCESS-1'])
            ->assertOk();

        // Create/batch side: non-root cannot mint 100% or self/staff.
        $this->actingAs($editor)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 100,
        ])->assertForbidden();
        $this->actingAs($editor)->postJson('/api/admin/vouchers', [
            'type' => 'access', 'allowed_email' => $editor->email,
        ])->assertForbidden();
        $this->actingAs($editor)->postJson('/api/admin/vouchers/batch', [
            'count' => 2, 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 100,
        ])->assertForbidden();
        $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 100,
        ])->assertCreated();
    }

    /** W-2: epsilon plans are root-only; repricing editor cannot buy. */
    public function test_w2_epsilon_plan_and_editor_self_order_blocked(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $root = $this->makeUser('root');
        $student = $this->makeUser();

        // Probe shapes: 0.01/366, promo below 10, promo below 1%.
        foreach ([
            ['price' => 0.01, 'duration_days' => 366],
            ['price' => 500, 'promo_price' => 4, 'duration_days' => 30],
            ['price' => 5000, 'promo_price' => 40, 'duration_days' => 365],
            // Duration/price sanity: 30 BDT cannot buy 366 days.
            ['price' => 30, 'duration_days' => 366],
        ] as $shape) {
            $this->actingAs($admin)->postJson('/api/admin/plans', array_merge(
                ['name_en' => 'Epsilon', 'name_bn' => 'x'], $shape))->assertForbidden();
        }
        // A sane cheap plan is still allowed for non-root.
        $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'CheapYear', 'name_bn' => 'x', 'price' => 100, 'duration_days' => 366,
        ])->assertCreated();

        // Editor lowers a root plan: epsilon is forbidden outright…
        $plan = $this->actingAs($root)->postJson('/api/admin/plans', [
            'name_en' => 'Premium', 'name_bn' => 'x', 'price' => 5000, 'duration_days' => 365,
        ])->assertCreated()->json('plan');
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['price' => 0.01])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['promo_price' => 40])->assertForbidden();
        // …a normal reprice works but the editor cannot buy it.
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['price' => 4000])->assertOk()
            ->assertJsonPath('plan.updated_by', $admin->id);
        $this->assertErrorEnvelope($this->actingAs($admin)->postJson('/api/orders',
            ['plan_id' => $plan['id']]), 422, 'plan_creator_self_order_forbidden');
        $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan['id']])
            ->assertCreated()->assertJsonPath('order.total_amount', 4000);

        // A name-only editor is not an economics editor and may buy.
        $renamer = $this->adminWith(['manage_plans']);
        $this->actingAs($renamer)->patchJson("/api/admin/plans/{$plan['id']}",
            ['name_en' => 'Premium Plus'])->assertOk();
        $this->actingAs($renamer)->postJson('/api/orders', ['plan_id' => $plan['id']])
            ->assertCreated();

        // Root epsilon plan: non-root cannot activate, root can,
        // students may then order it (root approval).
        $epsilon = $this->actingAs($root)->postJson('/api/admin/plans', [
            'name_en' => 'Trial', 'name_bn' => 'x', 'price' => 0.01,
            'duration_days' => 30, 'is_active' => false,
        ])->assertCreated()->json('plan');
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$epsilon['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($root)->patchJson("/api/admin/plans/{$epsilon['id']}",
            ['is_active' => true])->assertOk();
        $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $epsilon['id']])
            ->assertCreated()->assertJsonPath('order.total_amount', 0.01);
    }

    /** W-3: cumulative horizon — repeat grant/extend cannot stack years. */
    public function test_w3_subscription_cumulative_horizon_cap(): void
    {
        $admin = $this->adminWith(['manage_subscriptions']);
        $root = $this->makeUser('root');
        $student = $this->makeUser();

        $sub = $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'duration_days' => 366,
        ])->assertCreated()->json('subscription');
        $this->assertLessThanOrEqual(
            now()->addDays(366)->addMinute()->timestamp,
            strtotime($sub['expires_at']));

        // Probe shape: extend +366 repeatedly — first repeat already
        // breaks the cumulative horizon, as does a fresh grant.
        $this->assertErrorEnvelope($this->actingAs($admin)
            ->postJson("/api/admin/subscriptions/{$sub['id']}/extend", ['days' => 366]),
            403, 'subscription_horizon_cap');
        $this->assertErrorEnvelope($this->actingAs($admin)
            ->postJson("/api/admin/subscriptions/{$sub['id']}/extend", ['days' => 1]),
            403, 'subscription_horizon_cap');
        $this->assertErrorEnvelope($this->actingAs($admin)
            ->postJson('/api/admin/subscriptions', [
                'user_id' => $student->id, 'duration_days' => 30,
            ]), 403, 'subscription_horizon_cap');
        $this->assertLessThanOrEqual(
            now()->addDays(366)->addMinute()->timestamp,
            strtotime((string) DB::table('subscriptions')->where('id', $sub['id'])->value('expires_at')));

        // Reciprocal pair: each may receive 366d, neither can stack.
        $a = $this->adminWith(['manage_subscriptions']);
        $b = $this->adminWith(['manage_subscriptions']);
        $subB = $this->actingAs($a)->postJson('/api/admin/subscriptions', [
            'user_id' => $b->id, 'duration_days' => 366,
        ])->assertCreated()->json('subscription');
        $this->actingAs($b)->postJson('/api/admin/subscriptions', [
            'user_id' => $a->id, 'duration_days' => 366,
        ])->assertCreated();
        $this->assertErrorEnvelope($this->actingAs($a)
            ->postJson("/api/admin/subscriptions/{$subB['id']}/extend", ['days' => 30]),
            403, 'subscription_horizon_cap');

        // Root can still grant beyond the horizon; audit carries expiry.
        $this->actingAs($root)->postJson("/api/admin/subscriptions/{$sub['id']}/extend",
            ['days' => 366])->assertOk();
        $meta = json_decode((string) DB::table('audit_logs')
            ->where('action', 'subscription.granted')->orderByDesc('id')->value('meta'), true);
        $this->assertArrayHasKey('expires_at', $meta);
    }

    /** W-4: dest ETag must equal source ETag; original key deleted. */
    public function test_w4_upload_verify_dest_etag_compare_and_original_deleted(): void
    {
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123',
            'R2_ACCESS_KEY_ID' => 'fake-access-key',
            'R2_SECRET_ACCESS_KEY' => 'fake-secret',
            'R2_BUCKET' => 'porikkhar-test',
        ]);
        $user = $this->makeUser();
        $png = "\x89PNG\r\n\x1a\n".str_repeat("\x00", 92);
        $mode = 'swapped-copy';
        $sourceKey = '';
        $deletes = [];
        Http::fake(function ($request) use (&$mode, &$sourceKey, &$deletes, $png) {
            if ($request->method() === 'DELETE') {
                $deletes[] = $request->url();

                return Http::response('', 204);
            }
            if ($request->method() === 'HEAD') {
                $isSource = $sourceKey !== '' && str_contains($request->url(), $sourceKey);
                $etag = ($mode === 'swapped-copy' && ! $isSource) ? '"swapped"' : '"abc123"';

                return Http::response('', 200, ['Content-Length' => '100',
                    'Content-Type' => 'image/png', 'ETag' => $etag]);
            }
            if ($request->method() === 'PUT') {
                return Http::response('<CopyObjectResult/>', 200);
            }

            return Http::response(substr($png, 0, 16), 206);
        });

        // Copy-race: dest bytes differ from sniffed source -> reject.
        $attId = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'payment_receipt', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertCreated()->json('attachment.id');
        $sourceKey = Attachment::find($attId)->r2_key;
        $this->assertErrorEnvelope($this->actingAs($user)
            ->postJson("/api/uploads/{$attId}/verify", []), 422, 'upload_not_verified');
        $this->assertSame('rejected', Attachment::find($attId)->status);
        $this->assertNotEmpty($deletes); // swapped dest cleaned up
        $this->assertTrue(DB::table('audit_logs')
            ->where('action', 'attachment.integrity_failed')->exists());

        // Happy path: identical ETag verifies, original key deleted.
        $mode = 'ok';
        $deletes = [];
        $att2Id = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'payment_receipt', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertCreated()->json('attachment.id');
        $sourceKey = Attachment::find($att2Id)->r2_key;
        $this->actingAs($user)->postJson("/api/uploads/{$att2Id}/verify", [])->assertOk()
            ->assertJsonPath('attachment.status', 'verified');
        $this->assertNotSame($sourceKey, Attachment::find($att2Id)->r2_key);
        $this->assertCount(1, $deletes);
        $this->assertStringContainsString($sourceKey, $deletes[0]);
    }

    /** W-5: manage_students cannot force-logout admins/root. */
    public function test_w5_force_logout_scope(): void
    {
        $studentsAdmin = $this->adminWith(['manage_students']);
        $adminsAdmin = $this->adminWith(['manage_students', 'manage_admins']);
        $targetAdmin = $this->makeUser('admin');
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        foreach ([$targetAdmin, $root, $student] as $u) {
            DB::table('sessions')->insert([
                'id' => 'sess-'.$u->id, 'user_id' => $u->id,
                'payload' => 'x', 'last_activity' => time(),
            ]);
        }

        // Probe shape: manage_students alone vs admin/root targets.
        $this->actingAs($studentsAdmin)
            ->postJson("/api/admin/users/{$targetAdmin->id}/force-logout", [])->assertForbidden();
        $this->actingAs($studentsAdmin)
            ->postJson("/api/admin/users/{$root->id}/force-logout", [])->assertForbidden();
        $this->assertSame(1, DB::table('sessions')->where('user_id', $targetAdmin->id)->count());

        // Students are in scope; manage_admins covers admins, not root.
        $this->actingAs($studentsAdmin)
            ->postJson("/api/admin/users/{$student->id}/force-logout", [])->assertOk()
            ->assertJsonPath('sessions_revoked', 1);
        $this->actingAs($adminsAdmin)
            ->postJson("/api/admin/users/{$root->id}/force-logout", [])->assertForbidden();
        $this->actingAs($adminsAdmin)
            ->postJson("/api/admin/users/{$targetAdmin->id}/force-logout", [])->assertOk()
            ->assertJsonPath('sessions_revoked', 1);
        $this->actingAs($root)
            ->postJson("/api/admin/users/{$root->id}/force-logout", [])->assertOk();
    }

    /** S-11: sustained attempt creation capped + anomaly audited. */
    public function test_s11_attempt_creation_rate_limit_and_anomaly(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $seedAttempts = function ($user, int $count): void {
            for ($i = 0; $i < $count; $i++) {
                DB::table('exam_attempts')->insert([
                    'user_id' => $user->id, 'mode' => 'practice', 'status' => 'graded',
                    'started_at' => now()->subMinutes(30), 'deadline_at' => now()->subMinutes(20),
                    'created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30),
                ]);
            }
        };

        // 40 practice starts in an hour: next is 429 + security event.
        $harvester = $this->makeUser();
        $seedAttempts($harvester, 40);
        $this->assertErrorEnvelope($this->actingAs($harvester)
            ->postJson('/api/exams/attempts', [
                'mode' => 'practice', 'subject_id' => $subject->id, 'question_count' => 1,
            ]), 429, 'attempt_rate_limited');
        $this->assertTrue(DB::table('security_events')
            ->where('user_id', $harvester->id)->where('type', 'attempt_rate_limited')->exists());

        // Half-rate: allowed, but an anomaly event is recorded once.
        $heavy = $this->makeUser();
        $seedAttempts($heavy, 20);
        $this->actingAs($heavy)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $subject->id, 'question_count' => 1,
        ])->assertCreated();
        $this->assertSame(1, DB::table('security_events')
            ->where('user_id', $heavy->id)->where('type', 'attempt_harvesting_anomaly')->count());

        // Scheduled exams are exempt: practice volume cannot lock a
        // student out of a live exam.
        ['level' => $level, 'subject' => $examSubject] = $this->makeCatalog();
        for ($i = 0; $i < 5; $i++) {
            $this->makeQuestion($examSubject);
        }
        $exam = Exam::create([
            'title_en' => 'Model', 'title_bn' => 'মডেল', 'mode' => 'scheduled',
            'level_id' => $level->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(),
            'duration_minutes' => 30, 'question_count' => 5, 'attempt_limit' => 0,
            'leaderboard_enabled' => true, 'status' => 'active', 'negative_marking' => true,
        ]);
        $this->actingAs($harvester)->postJson('/api/exams/attempts', [
            'exam_id' => $exam->id,
        ])->assertCreated();
    }

    /** S-14: sender-number mismatch soft-flagged for admin review. */
    public function test_s14_payment_sender_soft_binding(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $student->forceFill(['phone' => '01712345678'])->save();
        $admin = $this->adminWith(['approve_payments', 'view_orders']);

        // Matching sender (international format) is not flagged.
        $order = $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $payment = $this->actingAs($student)
            ->postJson("/api/orders/{$order['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-SENDER-OK', 'amount' => 500,
                'sender_number' => '+8801712345678',
            ])->assertCreated()->json('payment');
        $this->assertFalse($payment['sender_mismatch']);

        // Mismatched sender: accepted (soft), flagged + event recorded.
        $order2 = $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $payment2 = $this->actingAs($student)
            ->postJson("/api/orders/{$order2['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-SENDER-BAD', 'amount' => 500,
                'sender_number' => '01899999999',
            ])->assertCreated()->json('payment');
        $this->assertTrue($payment2['sender_mismatch']);
        $this->assertSame('sender_number_mismatch', $payment2['sender_flag_reason']);
        $this->assertTrue(DB::table('security_events')
            ->where('user_id', $student->id)->where('type', 'payment_sender_mismatch')->exists());

        // Admin list surfaces the flag; approval still works (step-up
        // friction) and the audit record carries the flag.
        $listed = collect($this->actingAs($admin)->getJson('/api/admin/payments')
            ->assertOk()->json('data'))->firstWhere('id', $payment2['id']);
        $this->assertTrue($listed['sender_mismatch']);
        $this->actingAs($admin)->postJson("/api/admin/payments/{$payment2['id']}/approve", [])
            ->assertOk();
        $meta = json_decode((string) DB::table('audit_logs')
            ->where('action', 'payment.approved')->orderByDesc('id')->value('meta'), true);
        $this->assertTrue($meta['sender_mismatch']);

        // No account phone on file: nothing to bind, not flagged.
        $noPhone = $this->makeUser();
        $order3 = $this->actingAs($noPhone)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $payment3 = $this->actingAs($noPhone)
            ->postJson("/api/orders/{$order3['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-SENDER-NOPHONE', 'amount' => 500,
                'sender_number' => '01899999999',
            ])->assertCreated()->json('payment');
        $this->assertFalse($payment3['sender_mismatch']);
    }
}
