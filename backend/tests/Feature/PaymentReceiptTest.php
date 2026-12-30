<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Payment;
use App\Support\PaymentReceiptSerializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Payment receipt linking + serialization: the verified receipt is
 * claimed (linked_to/used_at) by exactly one payment, and its
 * metadata + short-lived signed URL reach the owner student and
 * view_orders/approve_payments staff — nobody else.
 */
class PaymentReceiptTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123',
            'R2_ACCESS_KEY_ID' => 'fake-access-key',
            'R2_SECRET_ACCESS_KEY' => 'fake-secret',
            'R2_BUCKET' => 'porikkhar-test',
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function receipt($owner, string $purpose = 'payment_receipt', string $status = 'verified'): Attachment
    {
        return Attachment::create([
            'user_id' => $owner->id, 'purpose' => $purpose,
            'r2_key' => $purpose.'/'.$owner->id.'/'.uniqid().'.png',
            'content_type' => 'image/png', 'size_bytes' => 12345,
            'status' => $status, 'original_name' => 'bkash-receipt.png',
        ]);
    }

    private function orderCode($user, $plan): string
    {
        return $this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order.public_code');
    }

    private function pay($user, string $code, string $txid, array $extra = [])
    {
        return $this->actingAs($user)->postJson("/api/orders/{$code}/payments", array_merge([
            'method' => 'bkash', 'transaction_id' => $txid, 'amount' => 500,
        ], $extra));
    }

    public function test_receipt_linked_claimed_and_serialized_for_owner(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $receipt = $this->receipt($student);
        $code = $this->orderCode($student, $plan);

        // Checkout sends both fields with the same id.
        $response = $this->pay($student, $code, 'TXN-RECEIPT-OK', [
            'attachment_id' => $receipt->id,
            'receipt_attachment_id' => $receipt->id,
        ])->assertCreated();

        $paymentId = $response->json('payment.id');
        $response->assertJsonPath('payment.attachment_id', $receipt->id)
            ->assertJsonPath('payment.receipt_attachment_id', $receipt->id)
            ->assertJsonPath('payment.receipt.id', $receipt->id)
            ->assertJsonPath('payment.receipt.original_name', 'bkash-receipt.png')
            ->assertJsonPath('payment.receipt.content_type', 'image/png')
            ->assertJsonPath('payment.receipt.size_bytes', 12345)
            ->assertJsonPath('payment.receipt.linked_to', 'payment:'.$paymentId);
        $url = $response->json('payment.receipt.url');
        $this->assertIsString($url);
        $this->assertStringContainsString($receipt->r2_key, $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
        $this->assertStringContainsString('X-Amz-Expires=300', $url);
        $this->assertSame($url, $response->json('payment.receipt.download_url'));
        $this->assertSame($url, $response->json('payment.receipt_url'));
        $this->assertSame($url, $response->json('payment.attachment.url'));

        // Claim landed on the attachment row itself.
        $claimed = Attachment::find($receipt->id);
        $this->assertSame('payment:'.$paymentId, $claimed->linked_to);
        $this->assertNotNull($claimed->used_at);

        // Owner order detail carries the same receipt.
        $detail = $this->actingAs($student)->getJson("/api/orders/{$code}")->assertOk();
        $detail->assertJsonPath('order.payments.0.receipt.id', $receipt->id);
        $this->assertStringContainsString('X-Amz-Signature=',
            (string) $detail->json('order.payments.0.receipt.url'));
    }

    public function test_receipt_attachment_id_alias_alone_links(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $receipt = $this->receipt($student);
        $code = $this->orderCode($student, $plan);

        $this->pay($student, $code, 'TXN-RECEIPT-ALIAS', [
            'receipt_attachment_id' => $receipt->id,
        ])->assertCreated()
            ->assertJsonPath('payment.attachment_id', $receipt->id)
            ->assertJsonPath('payment.receipt.id', $receipt->id);
        $this->assertNotNull(Attachment::find($receipt->id)->used_at);
    }

    public function test_mismatched_attachment_fields_rejected_422(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $a = $this->receipt($student);
        $b = $this->receipt($student);
        $code = $this->orderCode($student, $plan);

        $this->assertErrorEnvelope($this->pay($student, $code, 'TXN-RECEIPT-MISMATCH', [
            'attachment_id' => $a->id,
            'receipt_attachment_id' => $b->id,
        ]), 422, 'receipt_attachment_mismatch');

        // Nothing claimed, no payment recorded.
        $this->assertNull(Attachment::find($a->id)->used_at);
        $this->assertNull(Attachment::find($b->id)->used_at);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_reuse_other_user_purpose_and_unverified_blocked(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $other = $this->makeUser();
        $receipt = $this->receipt($student);
        $code = $this->orderCode($student, $plan);
        $this->pay($student, $code, 'TXN-RECEIPT-FIRST', ['attachment_id' => $receipt->id])
            ->assertCreated();

        // Reuse for a second payment: already claimed, so not found.
        $code2 = $this->orderCode($student, $plan);
        $this->assertErrorEnvelope(
            $this->pay($student, $code2, 'TXN-RECEIPT-REUSE', ['attachment_id' => $receipt->id]),
            404, 'attachment_not_found');

        // Another user's receipt, cross-purpose file, unverified file.
        $foreign = $this->receipt($other);
        $this->assertErrorEnvelope(
            $this->pay($student, $code2, 'TXN-RECEIPT-FOREIGN', ['attachment_id' => $foreign->id]),
            404, 'attachment_not_found');
        $support = $this->receipt($student, 'support');
        $this->assertErrorEnvelope(
            $this->pay($student, $code2, 'TXN-RECEIPT-PURPOSE', ['receipt_attachment_id' => $support->id]),
            404, 'attachment_not_found');
        foreach (['pending', 'rejected'] as $status) {
            $unverified = $this->receipt($student, 'payment_receipt', $status);
            $this->assertErrorEnvelope(
                $this->pay($student, $code2, 'TXN-RECEIPT-'.strtoupper($status),
                    ['attachment_id' => $unverified->id]),
                404, 'attachment_not_found');
        }
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_receipt_visible_to_admin_contexts_only(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $receipt = $this->receipt($student);
        $code = $this->orderCode($student, $plan);
        $paymentId = $this->pay($student, $code, 'TXN-RECEIPT-ADMIN', [
            'attachment_id' => $receipt->id,
        ])->assertCreated()->json('payment.id');
        $payment = Payment::find($paymentId);

        // view_orders admin: payments list + orders list carry receipt.
        $ordersAdmin = $this->makeUser('admin');
        $this->grant($ordersAdmin, 'view_orders');
        $list = $this->actingAs($ordersAdmin)->getJson('/api/admin/payments')->assertOk();
        $list->assertJsonPath('data.0.receipt.id', $receipt->id)
            ->assertJsonPath('data.0.receipt_attachment_id', $receipt->id);
        $this->assertStringContainsString('X-Amz-Signature=',
            (string) $list->json('data.0.receipt.url'));
        $this->assertSame($list->json('data.0.receipt.url'), $list->json('data.0.receipt_url'));
        $orders = $this->actingAs($ordersAdmin)->getJson('/api/admin/orders')->assertOk();
        $orders->assertJsonPath('data.0.payments.0.receipt.id', $receipt->id);
        $this->assertStringContainsString('X-Amz-Signature=',
            (string) $orders->json('data.0.payments.0.receipt.url'));

        // approve_payments admin: approve response carries receipt.
        $approver = $this->makeUser('admin');
        $this->grant($approver, 'approve_payments');
        $approved = $this->actingAs($approver)
            ->postJson("/api/admin/payments/{$paymentId}/approve", [])->assertOk();
        $approved->assertJsonPath('payment.receipt.id', $receipt->id);
        $this->assertStringContainsString('X-Amz-Signature=',
            (string) $approved->json('payment.receipt.url'));

        // Nobody else: other student, unrelated staff, reject-only
        // staff (download-url map is view_orders/approve_payments),
        // and no viewer at all all get null from the serializer.
        $this->assertNull(PaymentReceiptSerializer::forPayment($payment, $this->makeUser()));
        $supportAdmin = $this->makeUser('admin');
        $this->grant($supportAdmin, 'manage_support');
        $this->assertNull(PaymentReceiptSerializer::forPayment($payment, $supportAdmin));
        $rejecter = $this->makeUser('admin');
        $this->grant($rejecter, 'reject_payments');
        $this->assertNull(PaymentReceiptSerializer::forPayment($payment, $rejecter));
        $this->assertNull(PaymentReceiptSerializer::forPayment($payment, null));
        // And the endpoints themselves stay gated.
        $this->actingAs($supportAdmin)->getJson('/api/admin/payments')->assertForbidden();
        $this->actingAs($this->makeUser())->getJson("/api/orders/{$code}")->assertNotFound();
    }

    public function test_payment_without_receipt_and_unconfigured_storage(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $code = $this->orderCode($student, $plan);
        $this->pay($student, $code, 'TXN-NO-RECEIPT')->assertCreated()
            ->assertJsonPath('payment.receipt', null)
            ->assertJsonPath('payment.receipt_url', null)
            ->assertJsonPath('payment.receipt_attachment_id', null);

        // R2 unconfigured: metadata still present, URL null (no crash).
        $this->clearIntegrationConfig();
        $receipt = $this->receipt($student);
        $code2 = $this->orderCode($student, $plan);
        $this->pay($student, $code2, 'TXN-RECEIPT-NOR2', ['attachment_id' => $receipt->id])
            ->assertCreated()
            ->assertJsonPath('payment.receipt.id', $receipt->id)
            ->assertJsonPath('payment.receipt.url', null)
            ->assertJsonPath('payment.receipt_url', null);
    }
}
