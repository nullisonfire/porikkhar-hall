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
 * Security fix loop 2: probe-as-proof tests for the variant loopholes
 * V-1..V-8 and the S-08 register oracle (upgrade-security-verify2.md).
 * Each test replays the verifier's bypass shape, not the original one.
 */
class SecurityLoop2Test extends TestCase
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

    /** V-1: free plan + any discount voucher must not skip the ledger. */
    public function test_v1_free_plan_with_voucher_second_claim_rejected(): void
    {
        $plan = $this->makePlan(0, 30);
        $this->makeVoucher('TEN-PERCENT-1', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $this->makeVoucher('TEN-PERCENT-2', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id])->assertCreated();
        $expiry = DB::table('subscriptions')->where('user_id', $user->id)->value('expires_at');

        // Probe shape: second claim with a distinct discount code.
        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'TEN-PERCENT-1',
        ]), 422, 'free_plan_already_claimed');
        $this->assertSame($expiry, DB::table('subscriptions')->where('user_id', $user->id)->value('expires_at'));

        // Reverse order: voucher first, plain second — also capped.
        $user2 = $this->makeUser();
        $this->actingAs($user2)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'TEN-PERCENT-2',
        ])->assertCreated();
        $this->assertErrorEnvelope($this->actingAs($user2)->postJson('/api/orders', [
            'plan_id' => $plan->id,
        ]), 422, 'free_plan_already_claimed');
    }

    /** V-2: promo_price=0 / long duration / activation are root-only. */
    public function test_v2_manage_plans_cannot_mint_free_or_long_plan(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $root = $this->makeUser('root');

        // Probe shape: price=500, promo=0, duration=3650.
        $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'Sneaky', 'name_bn' => 'x', 'price' => 500,
            'promo_price' => 0, 'duration_days' => 3650,
        ])->assertForbidden();
        // Duration cap alone.
        $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'Long', 'name_bn' => 'x', 'price' => 500, 'duration_days' => 3650,
        ])->assertForbidden();
        // Promo must be a real discount.
        $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'FakePromo', 'name_bn' => 'x', 'price' => 500,
            'promo_price' => 500, 'duration_days' => 30,
        ])->assertStatus(422);

        $plan = $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'Normal', 'name_bn' => 'x', 'price' => 500,
            'promo_price' => 399, 'duration_days' => 30,
        ])->assertCreated()->json('plan');

        // PATCH fragments judged on merged state.
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['promo_price' => 0])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['duration_days' => 3650])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}",
            ['price' => 0])->assertForbidden();

        // Root creates an inactive free plan; non-root cannot activate it
        // (root activation is the approval), root can.
        $free = $this->actingAs($root)->postJson('/api/admin/plans', [
            'name_en' => 'Free', 'name_bn' => 'x', 'price' => 0,
            'duration_days' => 30, 'is_active' => false,
        ])->assertCreated()->json('plan');
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$free['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($root)->patchJson("/api/admin/plans/{$free['id']}",
            ['is_active' => true])->assertOk();

        // Creator cannot order own promo plan; a student can.
        $this->assertErrorEnvelope($this->actingAs($admin)->postJson('/api/orders',
            ['plan_id' => $plan['id']]), 422, 'plan_creator_self_order_forbidden');
        $student = $this->makeUser();
        $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan['id']])
            ->assertCreated()->assertJsonPath('order.total_amount', 399);
    }

    /** V-3: scheduled paper is server-shuffled even with randomize=false. */
    public function test_v3_scheduled_exam_randomize_false_still_shuffled(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            ['question' => $q] = $this->makeQuestion($subject);
            $ids[] = $q->id;
        }
        $exam = Exam::create([
            'title_en' => 'Model', 'title_bn' => 'মডেল', 'mode' => 'scheduled',
            'level_id' => $level->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(),
            'duration_minutes' => 30, 'question_count' => 5, 'attempt_limit' => 0,
            'leaderboard_enabled' => true, 'status' => 'active', 'negative_marking' => true,
        ]);

        $papers = [];
        for ($i = 0; $i < 3; $i++) {
            $student = $this->makeUser();
            $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
                'exam_id' => $exam->id, 'randomize' => false,
            ])->assertCreated()->json('attempt');
            $paper = collect($attempt['questions'])->pluck('id')->all();
            // Never the deterministic lowest-ids paper.
            $this->assertNotSame(array_slice($ids, 0, 5), $paper);
            $papers[] = $paper;
        }
        // Per-attempt seeds: papers differ across candidates.
        $this->assertGreaterThan(1, count(array_unique(array_map(
            fn ($p) => implode(',', $p), $papers))));
    }

    /** V-4: reservation held through payment review; expired orders dead. */
    public function test_v4_voucher_reservation_held_and_expired_order_rejected(): void
    {
        $plan = $this->makePlan(500, 30);
        $voucher = $this->makeVoucher('DISCOUNT-HOLD-1', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $student = $this->makeUser();
        $admin = $this->adminWith(['approve_payments']);

        $order = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-HOLD-1',
        ])->assertCreated()->json('order');
        $payment = $this->actingAs($student)->postJson("/api/orders/{$order['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-HOLD-1', 'amount' => 450,
        ])->assertCreated()->json('payment');

        // Age everything past 72h, run prune: reservation must survive
        // because a payment is under review.
        DB::table('orders')->where('id', $order['id'])
            ->update(['expires_at' => now()->subHour()]);
        // Payment was submitted in time, before the window closed.
        DB::table('payments')->where('id', $payment['id'])
            ->update(['created_at' => now()->subHours(2)]);
        DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)
            ->update(['expires_at' => now()->subHour()]);
        $this->artisan('ph:prune')->assertExitCode(0);
        $this->assertSame('reserved',
            DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->value('status'));
        $this->assertSame('payment_submitted',
            DB::table('orders')->where('id', $order['id'])->value('status'));

        // In-time payment still approves after the order window…
        $this->actingAs($admin)->postJson("/api/admin/payments/{$payment['id']}/approve", [])
            ->assertOk();
        $this->assertSame('confirmed',
            DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->value('status'));
        // …and the voucher cannot be reused by the same user.
        $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-HOLD-1',
        ])->assertStatus(422)->assertJsonPath('error.code', 'voucher_invalid');

        // Payment submission on an already-expired order is rejected
        // without waiting for the prune cron.
        $student2 = $this->makeUser();
        $order2 = $this->actingAs($student2)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        DB::table('orders')->where('id', $order2['id'])
            ->update(['expires_at' => now()->subMinute()]);
        $this->assertErrorEnvelope($this->actingAs($student2)
            ->postJson("/api/orders/{$order2['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-LATE-1', 'amount' => 500,
            ]), 422, 'order_expired');

        // Approval fails closed if the reservation was lost.
        $voucher2 = $this->makeVoucher('DISCOUNT-HOLD-2', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $student3 = $this->makeUser();
        $order3 = $this->actingAs($student3)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'DISCOUNT-HOLD-2',
        ])->assertCreated()->json('order');
        $payment3 = $this->actingAs($student3)->postJson("/api/orders/{$order3['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-HOLD-3', 'amount' => 450,
        ])->assertCreated()->json('payment');
        DB::table('voucher_redemptions')->where('voucher_id', $voucher2->id)
            ->update(['status' => 'released']);
        $this->assertErrorEnvelope($this->actingAs($admin)
            ->postJson("/api/admin/payments/{$payment3['id']}/approve", []),
            422, 'voucher_reservation_lost');
    }

    /** V-5: signed content-length, fail-closed sniff, ETag + key rotation. */
    public function test_v5_upload_verify_fail_closed_and_rotates_key(): void
    {
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123',
            'R2_ACCESS_KEY_ID' => 'fake-access-key',
            'R2_SECRET_ACCESS_KEY' => 'fake-secret',
            'R2_BUCKET' => 'porikkhar-test',
        ]);
        $user = $this->makeUser();
        $png = "\x89PNG\r\n\x1a\n".str_repeat("\x00", 92); // 100 bytes

        $presign = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'payment_receipt', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertCreated();
        // Content-Length is a signed header, so size is enforced by R2.
        $this->assertStringContainsString('content-length',
            urldecode($presign->json('upload.url')));
        $this->assertSame('100', (string) $presign->json('upload.headers.Content-Length'));
        $attId = $presign->json('attachment.id');
        $oldKey = Attachment::find($attId)->r2_key;

        // Sniff failure (range GET 500) must NOT verify (fail closed).
        $mode = 'sniff500';
        Http::fake(function ($request) use (&$mode, $png) {
            if ($request->method() === 'HEAD') {
                return Http::response('', 200, ['Content-Length' => '100', 'Content-Type' => 'image/png',
                    'ETag' => $mode === 'swapped' ? '"swapped"' : '"abc123"']);
            }
            if ($request->method() === 'PUT') {
                return Http::response('<CopyObjectResult/>', 200);
            }

            return match ($mode) {
                'sniff500' => Http::response('nope', 500),
                'badmagic' => Http::response(str_repeat('X', 16), 206),
                default => Http::response(substr($png, 0, 16), 206),
            };
        });
        $this->actingAs($user)->postJson("/api/uploads/{$attId}/verify", [])->assertStatus(422);
        $this->assertSame('pending', Attachment::find($attId)->status);

        // Magic mismatch rejects the row.
        $mode = 'badmagic';
        $this->actingAs($user)->postJson("/api/uploads/{$attId}/verify", [])->assertStatus(422);
        $this->assertSame('rejected', Attachment::find($attId)->status);

        // Happy path: HEAD + range + COPY + HEAD(dest); key rotates, ETag stored.
        $presign2 = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'payment_receipt', 'content_type' => 'image/png', 'size_bytes' => 100,
        ])->assertCreated();
        $att2Id = $presign2->json('attachment.id');
        $oldKey2 = Attachment::find($att2Id)->r2_key;
        $mode = 'ok';
        $this->actingAs($user)->postJson("/api/uploads/{$att2Id}/verify", [])->assertOk()
            ->assertJsonPath('attachment.status', 'verified');
        $att2 = Attachment::find($att2Id);
        $this->assertNotSame($oldKey2, $att2->r2_key);
        $this->assertSame('abc123', $att2->etag);

        // Overwrite-after-verify is detected at download via ETag.
        $mode = 'swapped';
        $this->assertErrorEnvelope($this->actingAs($user)
            ->getJson("/api/uploads/{$att2Id}/download-url"), 422, 'attachment_integrity_failed');
        $this->assertSame('rejected', Attachment::find($att2Id)->status);
    }

    /** V-6: manage_permissions cannot strip admins of unheld/sensitive keys. */
    public function test_v6_permission_stripping_blocked(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $actor = $this->adminWith(['manage_permissions', 'manage_questions']);
        $victim = $this->adminWith(['manage_settings', 'approve_payments', 'manage_questions']);

        // Probe shape: PUT [] on a stronger admin.
        $this->actingAs($actor)->putJson("/api/admin/users/{$victim->id}/permissions",
            ['permissions' => []])->assertForbidden();
        // Removing only the sensitive keys is still root-only.
        $this->actingAs($actor)->putJson("/api/admin/users/{$victim->id}/permissions",
            ['permissions' => ['manage_questions']])->assertForbidden();
        $this->assertSame(3, $victim->fresh()->permissions()->count());

        // Removing a held, non-sensitive key is allowed.
        $peer = $this->adminWith(['manage_questions']);
        $this->actingAs($actor)->putJson("/api/admin/users/{$peer->id}/permissions",
            ['permissions' => []])->assertOk();
        $this->assertSame(0, $peer->fresh()->permissions()->count());
    }

    /** V-7: download purpose scope + single-use attachment claims. */
    public function test_v7_attachment_download_scope_and_single_use(): void
    {
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123',
            'R2_ACCESS_KEY_ID' => 'fake-access-key',
            'R2_SECRET_ACCESS_KEY' => 'fake-secret',
            'R2_BUCKET' => 'porikkhar-test',
        ]);
        $owner = $this->makeUser();
        $mk = fn (string $purpose, string $status = 'verified') => Attachment::create([
            'user_id' => $owner->id, 'purpose' => $purpose,
            'r2_key' => $purpose.'/'.$owner->id.'/'.uniqid().'.png',
            'content_type' => 'image/png', 'size_bytes' => 10, 'status' => $status,
        ]);
        $receipt = $mk('payment_receipt');
        $support = $mk('support');
        $pending = $mk('payment_receipt', 'pending');

        $ordersAdmin = $this->adminWith(['view_orders']);
        $supportAdmin = $this->adminWith(['manage_support']);
        // view_orders reads receipts only, never support files.
        $this->actingAs($ordersAdmin)->getJson("/api/uploads/{$receipt->id}/download-url")->assertOk();
        $this->actingAs($ordersAdmin)->getJson("/api/uploads/{$support->id}/download-url")->assertNotFound();
        // manage_support reads support files only, never receipts.
        $this->actingAs($supportAdmin)->getJson("/api/uploads/{$support->id}/download-url")->assertOk();
        $this->actingAs($supportAdmin)->getJson("/api/uploads/{$receipt->id}/download-url")->assertNotFound();
        // Pending attachments are not downloadable, even by the owner.
        $this->actingAs($owner)->getJson("/api/uploads/{$pending->id}/download-url")->assertNotFound();

        // Support first-message attachment is claimed: no re-attach.
        $this->actingAs($owner)->postJson('/api/support/conversations', [
            'subject' => 'Help please', 'body' => 'see file', 'attachment_id' => $support->id,
        ])->assertCreated();
        $this->assertNotNull(Attachment::find($support->id)->used_at);
        $this->actingAs($owner)->postJson('/api/support/conversations', [
            'subject' => 'Help again', 'body' => 'same file', 'attachment_id' => $support->id,
        ])->assertStatus(422);

        // One receipt backs exactly one payment.
        $plan = $this->makePlan(500, 30);
        $order = $this->actingAs($owner)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $this->actingAs($owner)->postJson("/api/orders/{$order['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-RECEIPT-1', 'amount' => 500,
            'attachment_id' => $receipt->id,
        ])->assertCreated();
        $order2 = $this->actingAs($owner)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order');
        $this->actingAs($owner)->postJson("/api/orders/{$order2['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-RECEIPT-2', 'amount' => 500,
            'attachment_id' => $receipt->id,
        ])->assertNotFound();

        // Cross-purpose: a support file cannot pose as a receipt.
        $support2 = $mk('support');
        $this->actingAs($owner)->postJson("/api/orders/{$order2['public_code']}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-RECEIPT-3', 'amount' => 500,
            'attachment_id' => $support2->id,
        ])->assertNotFound();
    }

    /** V-8: subscription self-grant, results split, question/PATCH coherence. */
    public function test_v8_control_plane_self_dealing_and_coherence(): void
    {
        $admin = $this->adminWith(['manage_subscriptions', 'view_results', 'manage_questions', 'manage_vouchers']);
        $student = $this->makeUser();

        // Self-grant / self-extend blocked; over-cap grant blocked.
        $this->assertErrorEnvelope($this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $admin->id, 'duration_days' => 3650,
        ]), 403, 'self_grant_forbidden');
        $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'duration_days' => 3650,
        ])->assertForbidden();
        $sub = $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'duration_days' => 30,
        ])->assertCreated()->json('subscription');
        $ownSub = $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'duration_days' => 30,
        ])->assertCreated()->json('subscription');
        // Granting again extends the same scope instead of stacking rows.
        $this->assertSame($sub['id'], $ownSub['id']);

        // view_results is read-only: invalidate needs manage_results.
        ['subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $subject->id, 'question_count' => 1,
        ])->assertCreated()->json('attempt');
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attempt['id']}/submit", [])->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/results')->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/results/{$attempt['id']}/invalidate",
            ['reason' => 'cheating'])->assertForbidden();
        $this->actingAs($admin)->postJson("/api/admin/results/{$attempt['id']}/regrade", [])
            ->assertForbidden();
        $resultsAdmin = $this->adminWith(['manage_results']);
        $this->actingAs($resultsAdmin)->postJson("/api/admin/results/{$attempt['id']}/invalidate",
            ['reason' => 'cheating'])->assertOk();

        // 0-option MCQ and 3-option true/false cannot enter the bank.
        $this->actingAs($admin)->postJson('/api/admin/questions', [
            'subject_id' => $subject->id, 'type' => 'single_choice',
            'body_en' => 'Q?', 'options' => [],
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/admin/questions', [
            'subject_id' => $subject->id, 'type' => 'true_false', 'body_en' => 'Q?',
            'options' => [
                ['body_en' => 'True', 'is_correct' => true],
                ['body_en' => 'False', 'is_correct' => false],
                ['body_en' => 'Maybe', 'is_correct' => false],
            ],
        ])->assertStatus(422);

        // PATCH coherence vs stored fields.
        ['subject' => $otherSubject, 'chapter' => $otherChapter] = $this->makeCatalog();
        ['question' => $q] = $this->makeQuestion($subject);
        $this->actingAs($admin)->patchJson("/api/admin/questions/{$q->id}",
            ['chapter_id' => $otherChapter->id])->assertStatus(422);
        $this->actingAs($admin)->patchJson("/api/admin/questions/{$q->id}",
            ['type' => 'numeric'])->assertStatus(422);
        $this->actingAs($admin)->patchJson("/api/admin/questions/{$q->id}",
            ['type' => 'numeric', 'numeric_answer' => 42])->assertOk();

        // Voucher PATCH window coherence vs stored starts_at.
        $voucher = $this->makeVoucher('WINDOW-CHECK-1', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 10,
            'starts_at' => now()->addDays(5), 'expires_at' => now()->addDays(10),
        ]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher->id}",
            ['expires_at' => now()->addDay()->toIso8601String()])->assertStatus(422);
    }

    /** S-08: login gate, public resend, reset proves mailbox. */
    public function test_s08_verification_first_login_and_resend(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Gate User', 'email' => 'gate@example.com',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ])->assertCreated()->assertJsonMissingPath('user');

        // Wrong password: generic 401, no verification leak.
        $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => 'gate@example.com', 'password' => 'wrong-password',
        ]), 401, 'invalid_credentials');
        // Correct password: verification gate.
        $this->assertErrorEnvelope($this->postJson('/api/auth/login', [
            'email' => 'gate@example.com', 'password' => 'password1234',
        ]), 403, 'email_not_verified');

        // Public resend is generic for known and unknown emails alike.
        $known = $this->postJson('/api/auth/email/resend', ['email' => 'gate@example.com']);
        $unknown = $this->postJson('/api/auth/email/resend', ['email' => 'ghost@example.com']);
        $known->assertOk();
        $this->assertSame($known->json(), $unknown->json());

        // Password reset proves mailbox ownership and unlocks login.
        $token = 'reset-token-'.str_repeat('b', 40);
        DB::table('password_reset_tokens')->insert(['email' => 'gate@example.com',
            'token' => hash('sha256', $token), 'created_at' => now()]);
        $this->postJson('/api/auth/password/reset', [
            'email' => 'gate@example.com', 'token' => $token,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertOk();
        $this->postJson('/api/auth/login', [
            'email' => 'gate@example.com', 'password' => 'new-password-1',
        ])->assertOk();
    }

    /** S-41: inactive chapter questions are never served. */
    public function test_s41_inactive_chapter_question_not_served(): void
    {
        ['subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $this->makeQuestion($subject, ['chapter_id' => $chapter->id]);
        $chapter->forceFill(['is_active' => false])->save();
        $student = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $subject->id, 'question_count' => 1,
        ]), 422, 'no_questions_available');
    }

    /** S-48: LIKE wildcards in search are literal. */
    public function test_s48_search_percent_is_literal(): void
    {
        $admin = $this->adminWith(['manage_subscriptions']);
        $pct = $this->makeUser();
        $pct->forceFill(['name' => '100% Real'])->save();
        $this->giveSubscription($pct);
        $plain = $this->makeUser();
        $this->giveSubscription($plain);

        $data = $this->actingAs($admin)
            ->getJson('/api/admin/subscriptions?q='.urlencode('%'))
            ->assertOk()->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($pct->id, $data[0]['user_id']);
    }
}
