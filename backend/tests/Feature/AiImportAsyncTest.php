<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use App\Jobs\ProcessAiImportJob;
use App\Models\Attachment;
use App\Models\FeatureFlag;
use App\Models\ImportBatch;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Async AI import: POST validates + queues (202, no Gemini call in
 * the request), ProcessAiImportJob stores a pending proposal/drafts
 * (never auto-commits), poll/cancel/retry/duplicate/stale semantics.
 * Queue is faked and the job handle() driven directly.
 */
class AiImportAsyncTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        config(['services.gemini.api_key' => null]);
        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => 'test-key']);
        Queue::fake();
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

    private function fakeAi(string $text): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            ], 200),
        ]);
    }

    private function fakePlanAi(): void
    {
        $this->fakeAi(json_encode(['items' => [[
            'name_en' => 'Monthly', 'name_bn' => 'মাসিক', 'price' => 500, 'duration_days' => 30,
        ]]]));
    }

    private function runJob(int $importId): void
    {
        (new ProcessAiImportJob($importId))->handle(app(AiImportController::class));
    }

    private function poll($user, int $importId)
    {
        return $this->actingAs($user)->getJson("/api/admin/imports/{$importId}")->assertOk();
    }

    public function test_post_queues_202_without_gemini_call_or_input_echo(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->fakePlanAi();
        $secretText = 'Monthly plan 500 taka SECRET-SOURCE-TEXT';

        $res = $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => $secretText])
            ->assertStatus(202)
            ->assertJsonPath('kind', 'plans')
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('import_batch.status', 'queued')
            ->assertJsonPath('import_batch.progress', 0)
            ->assertJsonPath('import_batch.attempts', 1);
        $importId = $res->json('import_id');
        $res->assertJsonPath('status_url', "/api/admin/imports/{$importId}");
        $this->assertStringNotContainsString('SECRET-SOURCE-TEXT', $res->getContent());
        $this->assertArrayNotHasKey('input', $res->json('import_batch.meta'));

        Http::assertNothingSent();
        Queue::assertPushedOn('ai-import', ProcessAiImportJob::class,
            fn (ProcessAiImportJob $job) => $job->importBatchId === $importId
                && $job->tries === 1 && $job->timeout === 180);

        $batch = ImportBatch::find($importId);
        $this->assertSame('queued', $batch->status);
        $this->assertSame($secretText, $batch->meta['input']['text']);
        $this->assertNotEmpty($batch->meta['input_hash']);
        $this->assertNull($batch->draft_questions);

        // Poll while queued: still no input echo.
        $poll = $this->poll($admin, $importId)
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('progress', 0)
            ->assertJsonPath('attempts', 1)
            ->assertJsonPath('error_code', null);
        $this->assertStringNotContainsString('SECRET-SOURCE-TEXT', $poll->getContent());
    }

    public function test_job_success_stores_pending_proposal_never_commits(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->fakePlanAi();
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500'])
            ->assertStatus(202)->json('import_id');

        $this->runJob($importId);

        $this->poll($admin, $importId)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('progress', 100)
            ->assertJsonPath('counts.valid', 1)
            ->assertJsonPath('proposal.items.0.name_en', 'Monthly')
            ->assertJsonPath('import_batch.status', 'pending');
        $batch = ImportBatch::find($importId);
        $this->assertNotEmpty($batch->meta['started_at']);
        $this->assertNotEmpty($batch->meta['finished_at']);
        $this->assertSame(0, DB::table('subscription_plans')->where('name_en', 'Monthly')->count());

        // Re-running the job on a decided batch is a no-op.
        $this->runJob($importId);
        $this->assertSame('pending', ImportBatch::find($importId)->status);
    }

    public function test_legacy_job_success_pending_review_drafts(): void
    {
        ['subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $admin = $this->adminWith(['import_questions']);
        $this->fakeAi(json_encode([[
            'body_en' => 'AI question?', 'body_bn' => 'AI প্রশ্ন?',
            'options' => [
                ['body_en' => 'Yes', 'body_bn' => 'হ্যাঁ', 'is_correct' => true],
                ['body_en' => 'No', 'body_bn' => 'না', 'is_correct' => false],
            ],
        ]]));

        $importId = $this->actingAs($admin)->postJson('/api/admin/questions/ai-import', [
            'subject_id' => $subject->id, 'chapter_id' => $chapter->id, 'text' => 'Source',
        ])->assertStatus(202)->assertJsonPath('status', 'queued')
            ->assertJsonPath('kind', 'questions')->json('import_id');
        Http::assertNothingSent();

        $this->runJob($importId);
        $this->poll($admin, $importId)
            ->assertJsonPath('status', 'pending_review')
            ->assertJsonPath('progress', 100)
            ->assertJsonPath('draft_questions.0.body_en', 'AI question?')
            ->assertJsonPath('import_batch.question_count', 1);
        $this->assertSame(0, DB::table('questions')->where('body_en', 'AI question?')->count());
    }

    public function test_job_failure_is_typed_on_batch_and_poll(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota'], 429)]);
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Plan A'])
            ->assertStatus(202)->json('import_id');

        $this->runJob($importId);

        $poll = $this->poll($admin, $importId)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_rate_limited')
            ->assertJsonPath('import_batch.meta.error.code', 'ai_rate_limited')
            ->assertJsonPath('import_batch.meta.error.provider_status', 429);
        $this->assertNotEmpty($poll->json('error_message_en'));
        $this->assertNotEmpty($poll->json('error_message_bn'));
        $this->assertLessThan(100, $poll->json('progress'));
        $batch = ImportBatch::find($importId);
        $this->assertSame($poll->json('error_message_en'), $batch->error);
        $this->assertNotEmpty($batch->meta['finished_at']);
        $this->assertNull($batch->draft_questions);
    }

    public function test_duplicate_queued_returns_existing_batch(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->fakePlanAi();

        $first = $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500'])
            ->assertStatus(202)->assertJsonPath('duplicate', false);
        $second = $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500'])
            ->assertStatus(202)->assertJsonPath('duplicate', true)
            ->assertJsonPath('status', 'queued');
        $this->assertSame($first->json('import_id'), $second->json('import_id'));
        $this->assertSame(1, ImportBatch::query()->count());
        Queue::assertPushed(ProcessAiImportJob::class, 1);

        // A different user with identical input gets their own batch.
        $other = $this->adminWith(['manage_plans']);
        $third = $this->actingAs($other)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500'])
            ->assertStatus(202)->assertJsonPath('duplicate', false);
        $this->assertNotSame($first->json('import_id'), $third->json('import_id'));

        // Once finished, the same input may be submitted again.
        $this->runJob($first->json('import_id'));
        $fourth = $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500'])
            ->assertStatus(202)->assertJsonPath('duplicate', false);
        $this->assertNotSame($first->json('import_id'), $fourth->json('import_id'));
    }

    public function test_cancel_queued_and_processing_discards_result(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $calls = 0;
        $cancelOnCall = null;
        Http::fake(['generativelanguage.googleapis.com/*' => function () use (&$calls, &$cancelOnCall) {
            $calls++;
            if ($cancelOnCall !== null) {
                ImportBatch::query()->whereKey($cancelOnCall)->update(['status' => 'cancelled']);
                $cancelOnCall = null;
            }

            return Http::response(['candidates' => [['content' => ['parts' => [[
                'text' => json_encode(['items' => [[
                    'name_en' => 'Monthly', 'name_bn' => 'মাসিক', 'price' => 500, 'duration_days' => 30,
                ]]]),
            ]]]]]], 200);
        }]);

        // Cancel while queued: the job later no-ops, no provider call.
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Cancel me'])
            ->assertStatus(202)->json('import_id');
        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/cancel", [])
            ->assertOk()->assertJsonPath('status', 'cancelled');
        $this->runJob($importId);
        Http::assertNothingSent();
        $this->poll($admin, $importId)->assertJsonPath('status', 'cancelled');

        // Cancel while processing (during the Gemini call): result discarded.
        $importId2 = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Cancel mid-flight'])
            ->assertStatus(202)->json('import_id');
        $cancelOnCall = $importId2;
        $this->runJob($importId2);
        $batch = ImportBatch::find($importId2);
        $this->assertSame('cancelled', $batch->status);
        $this->assertNull($batch->draft_questions);

        // A pending batch cannot be cancelled.
        $importId3 = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Finish me'])
            ->assertStatus(202)->json('import_id');
        $this->runJob($importId3);
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/imports/{$importId3}/cancel", []),
            422, 'import_not_cancellable');
    }

    public function test_retry_failed_and_cancelled_requeues_with_attempts(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $calls = 0;
        Http::fake(['generativelanguage.googleapis.com/*' => function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Http::response(['error' => 'quota'], 429);
            }

            return Http::response(['candidates' => [['content' => ['parts' => [[
                'text' => json_encode(['items' => [[
                    'name_en' => 'Monthly', 'name_bn' => 'মাসিক', 'price' => 500, 'duration_days' => 30,
                ]]]),
            ]]]]]], 200);
        }]);
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Retry me'])
            ->assertStatus(202)->json('import_id');
        $this->runJob($importId);
        $this->poll($admin, $importId)->assertJsonPath('status', 'failed');

        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/retry", [])
            ->assertStatus(202)->assertJsonPath('status', 'queued')
            ->assertJsonPath('import_batch.attempts', 2)
            ->assertJsonPath('import_batch.progress', 0)
            ->assertJsonPath('import_batch.error_code', null);
        Queue::assertPushed(ProcessAiImportJob::class, 2);
        $this->runJob($importId);
        $this->poll($admin, $importId)
            ->assertJsonPath('status', 'pending')->assertJsonPath('attempts', 2);

        // Pending is not retryable.
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/retry", []),
            422, 'import_not_retryable');

        // Cancelled is retryable too.
        $importId2 = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Cancel then retry'])
            ->assertStatus(202)->json('import_id');
        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId2}/cancel", [])->assertOk();
        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId2}/retry", [])
            ->assertStatus(202)->assertJsonPath('import_batch.attempts', 2);
        $this->runJob($importId2);
        $this->poll($admin, $importId2)->assertJsonPath('status', 'pending');
    }

    public function test_stale_queued_and_processing_fail_on_poll_with_cron_hint(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->fakePlanAi();

        $queuedId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Stale queued'])
            ->assertStatus(202)->json('import_id');
        $batch = ImportBatch::find($queuedId);
        $meta = $batch->meta;
        $meta['queued_at'] = now()->subMinutes(31)->toIso8601String();
        $batch->forceFill(['meta' => $meta])->save();
        DB::table('import_batches')->where('id', $queuedId)
            ->update(['updated_at' => now()->subMinutes(31)]);

        // Resubmitting the same input queues fresh (stale duplicate
        // is failed, not returned).
        $resubmitted = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Stale queued'])
            ->assertStatus(202)->assertJsonPath('duplicate', false);
        $this->assertNotSame($queuedId, $resubmitted->json('import_id'));

        $poll = $this->poll($admin, $queuedId)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_stale')
            ->assertJsonPath('import_batch.meta.error.check_cron', true);
        $this->assertStringContainsString('cron', $poll->json('error_message_en'));
        $this->assertNotEmpty($poll->json('error_message_bn'));

        // Stale-failed batches can be retried.
        $this->actingAs($admin)->postJson("/api/admin/imports/{$queuedId}/retry", [])
            ->assertStatus(202)->assertJsonPath('status', 'queued');

        $processingId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Stale processing'])
            ->assertStatus(202)->json('import_id');
        $batch = ImportBatch::find($processingId);
        $meta = $batch->meta;
        $meta['started_at'] = now()->subMinutes(11)->toIso8601String();
        $meta['progress'] = 10;
        $batch->forceFill(['status' => 'processing', 'meta' => $meta])->save();
        DB::table('import_batches')->where('id', $processingId)
            ->update(['updated_at' => now()->subMinutes(11)]);
        $this->poll($admin, $processingId)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'ai_stale');

        // Fresh processing is left alone.
        $freshId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Fresh processing'])
            ->assertStatus(202)->json('import_id');
        $batch = ImportBatch::find($freshId);
        $meta = $batch->meta;
        $meta['started_at'] = now()->subMinutes(2)->toIso8601String();
        $batch->forceFill(['status' => 'processing', 'meta' => $meta])->save();
        $this->poll($admin, $freshId)->assertJsonPath('status', 'processing');
    }

    public function test_poll_cancel_retry_permission_per_kind_and_owner(): void
    {
        $admin = $this->adminWith(['manage_plans']);
        $this->fakePlanAi();
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Mine'])
            ->assertStatus(202)->json('import_id');

        // Another admin without the kind permission: no poll/cancel/retry.
        $other = $this->adminWith(['manage_exams']);
        $this->assertErrorEnvelope($this->actingAs($other)->getJson("/api/admin/imports/{$importId}"),
            403, 'forbidden');
        $this->assertErrorEnvelope($this->actingAs($other)->postJson("/api/admin/imports/{$importId}/cancel", []),
            403, 'forbidden');
        $this->assertErrorEnvelope($this->actingAs($other)->postJson("/api/admin/imports/{$importId}/retry", []),
            403, 'forbidden');

        // Same-kind permission holder may poll; owner may cancel.
        $plansAdmin = $this->adminWith(['manage_plans']);
        $this->poll($plansAdmin, $importId)->assertJsonPath('status', 'queued');
        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/cancel", [])->assertOk();
    }

    public function test_image_payload_stores_attachment_id_only(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $admin = $this->adminWith(['import_questions']);
        config([
            'services.r2.access_key_id' => 'test-access',
            'services.r2.secret_access_key' => 'test-secret',
            'services.r2.bucket' => 'test-bucket',
            'services.r2.account_id' => 'test-account',
        ]);
        $attachment = Attachment::create([
            'user_id' => $admin->id, 'purpose' => 'question_image',
            'r2_key' => 'uploads/question.png', 'content_type' => 'image/png',
            'size_bytes' => 1234, 'status' => 'verified', 'original_name' => 'q.png',
        ]);

        // Someone else's attachment is rejected at enqueue time.
        $stranger = $this->adminWith(['import_questions']);
        $this->assertErrorEnvelope(
            $this->actingAs($stranger)->postJson('/api/admin/questions/ai-import', [
                'subject_id' => $subject->id, 'image_attachment_id' => $attachment->id,
            ]), 422, 'validation_failed');
        $this->assertSame(0, ImportBatch::query()->count());

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([[
                    'body_en' => 'From image?', 'body_bn' => 'ছবি থেকে?',
                    'options' => [
                        ['body_en' => 'Yes', 'body_bn' => 'হ্যাঁ', 'is_correct' => true],
                        ['body_en' => 'No', 'body_bn' => 'না', 'is_correct' => false],
                    ],
                ]])]]]]],
            ], 200),
            '*.r2.cloudflarestorage.com/*' => Http::response('fake-png-bytes', 200),
        ]);

        $importId = $this->actingAs($admin)->postJson('/api/admin/questions/ai-import', [
            'subject_id' => $subject->id, 'image_attachment_id' => $attachment->id,
        ])->assertStatus(202)->assertJsonPath('status', 'queued')->json('import_id');
        Http::assertNothingSent(); // image bytes fetched in the job, not the request

        $batch = ImportBatch::find($importId);
        $this->assertSame($attachment->id, $batch->meta['input']['image_attachment_id']);
        $this->assertStringNotContainsString(base64_encode('fake-png-bytes'),
            (string) json_encode($batch->meta));
        $this->assertArrayNotHasKey('data', $batch->meta['input']);

        $this->runJob($importId);
        $this->poll($admin, $importId)
            ->assertJsonPath('status', 'pending_review')
            ->assertJsonPath('draft_questions.0.body_en', 'From image?');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage')
            && ($request['contents'][0]['parts'][1]['inlineData']['mimeType'] ?? null) === 'image/png');
    }

    public function test_scheduler_has_dedicated_ai_import_burst(): void
    {
        \Illuminate\Support\Facades\Artisan::call('schedule:list');
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('--queue=ai-import', $output);
        $this->assertStringContainsString('--max-time=200', $output);
        $this->assertStringContainsString('--timeout=190', $output);
    }
}
