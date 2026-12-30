<?php

namespace App\Jobs;

use App\Http\Controllers\Api\AiImportController;
use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one queued AI import (Gemini) off the web request: the sync
 * call died behind Cloudflare/cPanel timeouts (502/504) on slow
 * provider responses. Dispatched on the dedicated "ai-import" queue,
 * drained by a scheduler burst every minute (routes/console.php).
 *
 * tries=1: a failed batch is retried explicitly by a human via
 * POST /admin/imports/{id}/retry, never silently re-spending quota.
 * timeout=180 covers the 120s Gemini budget + 30s image fetch +
 * parsing. The controller owns claim/cancel/failure bookkeeping and
 * never auto-commits: success only stores a pending proposal.
 */
class ProcessAiImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly int $importBatchId)
    {
        $this->onQueue('ai-import');
    }

    public function handle(AiImportController $controller): void
    {
        $controller->processQueuedBatch($this->importBatchId);
    }

    /**
     * Last-resort bookkeeping when the job itself dies outside the
     * controller's typed handling (e.g. worker timeout kill). Marks
     * a still queued/processing batch failed as ai_unexpected; a
     * cancelled/decided batch is left untouched. If even this cannot
     * run, poll-time stale marking (ai_stale) covers the batch.
     */
    public function failed(?Throwable $e): void
    {
        Log::error('AI import job failed', [
            'import_batch_id' => $this->importBatchId,
            'error' => $e !== null ? $e::class : null,
        ]);
        try {
            $batch = ImportBatch::query()->find($this->importBatchId);
            if ($batch === null || ! in_array($batch->status, ['queued', 'processing'], true)) {
                return;
            }
            $meta = array_merge(is_array($batch->meta) ? $batch->meta : [], [
                'error_code' => 'ai_unexpected',
                'error_message_en' => 'AI import failed unexpectedly. Please retry.',
                'error_message_bn' => 'AI আমদানি অপ্রত্যাশিতভাবে ব্যর্থ হয়েছে। আবার চেষ্টা করুন।',
                'error' => [
                    'code' => 'ai_unexpected',
                    'message_en' => 'AI import failed unexpectedly. Please retry.',
                    'message_bn' => 'AI আমদানি অপ্রত্যাশিতভাবে ব্যর্থ হয়েছে। আবার চেষ্টা করুন।',
                ],
                'finished_at' => now()->toIso8601String(),
            ]);
            ImportBatch::query()->whereKey($this->importBatchId)
                ->whereIn('status', ['queued', 'processing'])
                ->update([
                    'status' => 'failed',
                    'error' => 'AI import failed unexpectedly. Please retry.',
                    'meta' => json_encode($meta),
                    'updated_at' => now(),
                ]);
        } catch (Throwable) {
            // Stale marking on poll is the backstop.
        }
    }
}
