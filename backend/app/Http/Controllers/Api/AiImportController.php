<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\ImportBatch;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\R2Signer;
use App\Services\SettingsService;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * AI question import (Gemini) + import history.
 *
 * Guardrails: feature-flagged (ai_import), permission import_questions,
 * 501 when GEMINI_API_KEY is unset, fixed Google endpoint (no SSRF via
 * user URLs), extracted questions land as a pending_review batch and
 * only become (draft) questions after explicit human approval.
 */
class AiImportController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(private readonly SettingsService $settings) {}

    /** POST /admin/questions/ai-import {subject_id, chapter_id?, text?, image_attachment_id?, count?} */
    public function aiImport(Request $request): JsonResponse
    {
        if (! $this->settings->flagEnabled('ai_import', false)) {
            throw new ApiException('feature_disabled', 403, 'AI import is currently unavailable.', 'AI আমদানি এখন উপলব্ধ নয়।', ['feature' => 'ai_import']);
        }
        $apiKey = (string) (config('services.gemini.api_key') ?: '');
        if ($apiKey === '') {
            throw new ApiException('ai_not_configured', 501, 'AI import is not configured yet.', 'AI আমদানি এখনো চালু হয়নি।');
        }

        $v = $request->validate([
            'subject_id' => ['required', 'integer', 'min:1', 'exists:subjects,id'],
            'chapter_id' => ['nullable', 'integer', 'min:1', 'exists:chapters,id'],
            'text' => ['nullable', 'string', 'max:50000'],
            'image_attachment_id' => ['nullable', 'integer', 'min:1'],
            'count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'language' => ['nullable', Rule::in(['bn', 'en', 'both'])],
        ]);
        if (empty($v['text']) && empty($v['image_attachment_id'])) {
            throw new ApiException('validation_failed', 422, 'Provide text or an image attachment to extract questions from.', 'প্রশ্ন বের করতে টেক্সট বা ছবি দিন।');
        }
        if (! empty($v['chapter_id'])) {
            $chapterSubject = DB::table('chapters')->where('id', (int) $v['chapter_id'])->value('subject_id');
            if ((int) $chapterSubject !== (int) $v['subject_id']) {
                throw new ApiException('validation_failed', 422, 'Chapter does not belong to the subject.', 'অধ্যায়টি এই বিষয়ের নয়।');
            }
        }

        $count = (int) ($v['count'] ?? 10);
        $prompt = "Extract up to {$count} multiple-choice questions from the provided material. "
            .'Reply with ONLY a JSON array. Each item: {"body_en": string, "body_bn": string, '
            .'"options": [{"body_en": string, "body_bn": string, "is_correct": boolean}], '
            .'"explanation_en": string, "explanation_bn": string, "difficulty": "easy"|"medium"|"hard"}. '
            .'Exactly one option must be correct. Do not invent facts not in the material.';

        $parts = [['text' => $prompt]];
        if (! empty($v['text'])) {
            $parts[] = ['text' => $v['text']];
        }
        if (! empty($v['image_attachment_id'])) {
            $parts[] = $this->imagePart($request, (int) $v['image_attachment_id']);
        }

        $model = (string) (config('services.gemini.model') ?: 'gemini-2.0-flash');
        try {
            $response = Http::timeout(60)
                ->withHeaders(['x-goog-api-key' => $apiKey, 'Content-Type' => 'application/json'])
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [['parts' => $parts]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.2],
                ]);
        } catch (Throwable) {
            throw new ApiException('ai_unavailable', 502, 'AI service is unreachable right now.', 'AI সেবা এখন পাওয়া যাচ্ছে না।');
        }
        if (! $response->successful()) {
            throw new ApiException('ai_unavailable', 502, 'AI service returned an error.', 'AI সেবা ত্রুটি দিয়েছে।');
        }

        $text = (string) $response->json('candidates.0.content.parts.0.text', '');
        $drafts = $this->parseDrafts($text, $v);
        if ($drafts === []) {
            throw new ApiException('ai_no_questions', 422, 'No valid questions could be extracted.', 'কোনো সঠিক প্রশ্ন বের করা যায়নি।');
        }

        $batch = ImportBatch::create([
            'user_id' => $request->user()->id,
            'source' => 'ai',
            'status' => 'pending_review',
            'subject_id' => (int) $v['subject_id'],
            'chapter_id' => $v['chapter_id'] ?? null,
            'draft_questions' => json_encode($drafts),
            'question_count' => count($drafts),
            'meta' => ['model' => $model, 'requested_count' => $count],
        ]);
        AuditLogger::log($request, 'questions.ai_import_drafted', ImportBatch::class, $batch->id, ['count' => count($drafts)]);

        return $this->ok(
            'Draft questions extracted. Review and approve to add them to the bank.',
            'খসড়া প্রশ্ন বের করা হয়েছে। ব্যাংকে যোগ করতে যাচাই করে অনুমোদন দিন।',
            ['import_batch' => $this->serializeBatch($batch, true)],
            201,
        );
    }

    /** @return array<string, mixed> Gemini inlineData part for an owned verified image. */
    private function imagePart(Request $request, int $attachmentId): array
    {
        $attachment = Attachment::query()->where('user_id', $request->user()->id)->find($attachmentId);
        if ($attachment === null || $attachment->status !== 'verified'
            || ! in_array($attachment->purpose, ['question_image', 'support'], true)
            || ! str_starts_with((string) $attachment->content_type, 'image/')) {
            throw new ApiException('validation_failed', 422, 'Image attachment must be your verified upload.', 'ছবিটি আপনার যাচাইকৃত আপলোড হতে হবে।');
        }
        $signer = R2Signer::fromEnv();
        if ($signer === null) {
            throw new ApiException('storage_not_configured', 501, 'File storage is not configured yet.', 'ফাইল সংরক্ষণ এখনো চালু হয়নি।');
        }
        try {
            $response = Http::timeout(30)->get($signer->presignGet($attachment->r2_key, 300));
        } catch (Throwable) {
            throw new ApiException('ai_unavailable', 502, 'Could not read the uploaded image.', 'আপলোড করা ছবি পড়া যায়নি।');
        }
        if (! $response->successful() || strlen($response->body()) > 10 * 1024 * 1024) {
            throw new ApiException('validation_failed', 422, 'Image could not be read or is too large.', 'ছবি পড়া যায়নি বা অনেক বড়।');
        }

        return ['inlineData' => [
            'mimeType' => $attachment->content_type,
            'data' => base64_encode($response->body()),
        ]];
    }

    /**
     * Validate/normalize model output into draft question payloads.
     *
     * @return list<array<string, mixed>>
     */
    private function parseDrafts(string $text, array $input): array
    {
        $decoded = json_decode(trim($text), true);
        if (! is_array($decoded)) {
            // Tolerate code fences / surrounding prose.
            if (preg_match('/\[.*\]/s', $text, $m) === 1) {
                $decoded = json_decode($m[0], true);
            }
        }
        if (! is_array($decoded)) {
            return [];
        }
        if (isset($decoded['questions']) && is_array($decoded['questions'])) {
            $decoded = $decoded['questions'];
        }

        $drafts = [];
        foreach (array_slice($decoded, 0, 50) as $item) {
            if (! is_array($item) || ! isset($item['options']) || ! is_array($item['options'])) {
                continue;
            }
            $bodyEn = trim((string) ($item['body_en'] ?? ''));
            $bodyBn = trim((string) ($item['body_bn'] ?? ''));
            if ($bodyEn === '' && $bodyBn === '') {
                continue;
            }
            $options = [];
            $correct = 0;
            foreach (array_slice($item['options'], 0, 10) as $option) {
                if (! is_array($option)) {
                    continue;
                }
                $oEn = trim((string) ($option['body_en'] ?? $option['text_en'] ?? ''));
                $oBn = trim((string) ($option['body_bn'] ?? $option['text_bn'] ?? ''));
                if ($oEn === '' && $oBn === '') {
                    continue;
                }
                $isCorrect = filter_var($option['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $correct += $isCorrect ? 1 : 0;
                $options[] = ['body_en' => $oEn ?: $oBn, 'body_bn' => $oBn ?: $oEn, 'is_correct' => $isCorrect];
            }
            if (count($options) < 2 || $correct !== 1) {
                continue;
            }
            $drafts[] = [
                'subject_id' => (int) $input['subject_id'],
                'chapter_id' => $input['chapter_id'] ?? null,
                'type' => 'single_choice',
                'difficulty' => in_array($item['difficulty'] ?? null, ['easy', 'medium', 'hard'], true)
                    ? $item['difficulty'] : ($input['difficulty'] ?? 'medium'),
                'access_scope' => 'subscription',
                'status' => 'draft',
                'body_en' => $bodyEn ?: $bodyBn,
                'body_bn' => $bodyBn ?: $bodyEn,
                'explanation_en' => isset($item['explanation_en']) ? (string) $item['explanation_en'] : null,
                'explanation_bn' => isset($item['explanation_bn']) ? (string) $item['explanation_bn'] : null,
                'marks' => 1,
                'negative_marks' => 0,
                'source' => 'ai_import',
                'options' => $options,
            ];
        }

        return $drafts;
    }

    // ---- Import history ---------------------------------------------------------

    /** GET /admin/imports?source=&status= */
    public function importsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'source' => ['nullable', Rule::in(['json', 'ai'])],
            'status' => ['nullable', 'string', 'max:32'],
        ]);
        $p = ImportBatch::query()
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->query('source')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (ImportBatch $b) => $this->serializeBatch($b, false))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function importsShow(int $id): JsonResponse
    {
        $batch = ImportBatch::query()->find($id) ?? $this->notFound('Import batch not found.', 'আমদানি ব্যাচ পাওয়া যায়নি।');

        return response()->json(['import_batch' => $this->serializeBatch($batch, true)]);
    }

    /**
     * POST /admin/imports/{id}/approve {indexes?: int[], status?: draft|active}
     * Human approval commits selected drafts as questions.
     */
    public function importsApprove(Request $request, int $id): JsonResponse
    {
        $v = $request->validate([
            'indexes' => ['nullable', 'array', 'max:500'],
            'indexes.*' => ['integer', 'min:0'],
            'status' => ['nullable', Rule::in(['draft', 'active'])],
        ]);
        $batch = ImportBatch::query()->find($id) ?? $this->notFound('Import batch not found.', 'আমদানি ব্যাচ পাওয়া যায়নি।');
        if (! in_array($batch->status, ['pending_review', 'draft'], true)) {
            throw new ApiException('import_not_pending', 422, 'This import batch was already decided.', 'এই আমদানি ব্যাচের সিদ্ধান্ত ইতিমধ্যে হয়েছে।');
        }
        $drafts = json_decode((string) $batch->draft_questions, true);
        if (! is_array($drafts) || $drafts === []) {
            throw new ApiException('import_empty', 422, 'This import batch has no draft questions.', 'এই ব্যাচে খসড়া প্রশ্ন নেই।');
        }
        $selected = isset($v['indexes'])
            ? array_values(array_filter($drafts, fn ($_, $i) => in_array($i, $v['indexes'], true), ARRAY_FILTER_USE_BOTH))
            : $drafts;
        if ($selected === []) {
            throw new ApiException('import_empty', 422, 'No questions selected.', 'কোনো প্রশ্ন বাছাই করা হয়নি।');
        }

        $ids = DB::transaction(function () use ($selected, $v, $request): array {
            $ids = [];
            foreach ($selected as $draft) {
                $question = Question::create([
                    'subject_id' => (int) $draft['subject_id'],
                    'chapter_id' => $draft['chapter_id'] ?? null,
                    'type' => $draft['type'] ?? 'single_choice',
                    'difficulty' => $draft['difficulty'] ?? 'medium',
                    'access_scope' => $draft['access_scope'] ?? 'subscription',
                    'status' => $v['status'] ?? 'draft',
                    'body_en' => $draft['body_en'],
                    'body_bn' => $draft['body_bn'] ?? null,
                    'explanation_en' => $draft['explanation_en'] ?? null,
                    'explanation_bn' => $draft['explanation_bn'] ?? null,
                    'marks' => $draft['marks'] ?? 1,
                    'negative_marks' => $draft['negative_marks'] ?? 0,
                    'source' => $draft['source'] ?? 'ai_import',
                    'created_by' => $request->user()->id,
                ]);
                foreach (array_values($draft['options'] ?? []) as $i => $option) {
                    QuestionOption::create([
                        'question_id' => $question->id,
                        'body_en' => $option['body_en'],
                        'body_bn' => $option['body_bn'] ?? null,
                        'is_correct' => (bool) ($option['is_correct'] ?? false),
                        'sort_order' => $i,
                    ]);
                }
                $ids[] = (int) $question->id;
            }

            return $ids;
        });

        $batch->forceFill([
            'status' => 'committed',
            'imported_count' => count($ids),
            'meta' => array_merge(is_array($batch->meta) ? $batch->meta : [], ['question_ids' => $ids]),
        ])->save();
        AuditLogger::log($request, 'questions.import_approved', ImportBatch::class, $batch->id, ['count' => count($ids), 'ids' => $ids]);

        return $this->ok('Questions added to the bank.', 'প্রশ্ন ব্যাংকে যোগ করা হয়েছে।', [
            'import_batch' => $this->serializeBatch($batch->refresh(), false),
            'imported' => count($ids),
            'ids' => $ids,
        ]);
    }

    public function importsReject(Request $request, int $id): JsonResponse
    {
        $batch = ImportBatch::query()->find($id) ?? $this->notFound('Import batch not found.', 'আমদানি ব্যাচ পাওয়া যায়নি।');
        if (! in_array($batch->status, ['pending_review', 'draft'], true)) {
            throw new ApiException('import_not_pending', 422, 'This import batch was already decided.', 'এই আমদানি ব্যাচের সিদ্ধান্ত ইতিমধ্যে হয়েছে।');
        }
        $batch->forceFill(['status' => 'rejected'])->save();
        AuditLogger::log($request, 'questions.import_rejected', ImportBatch::class, $batch->id, []);

        return $this->ok('Import batch rejected.', 'আমদানি ব্যাচ প্রত্যাখ্যান করা হয়েছে।', [
            'import_batch' => $this->serializeBatch($batch->refresh(), false),
        ]);
    }

    private function serializeBatch(ImportBatch $b, bool $full): array
    {
        $data = [
            'id' => (int) $b->id, 'source' => $b->source, 'status' => $b->status,
            'subject_id' => $b->subject_id !== null ? (int) $b->subject_id : null,
            'chapter_id' => $b->chapter_id !== null ? (int) $b->chapter_id : null,
            'question_count' => (int) $b->question_count,
            'imported_count' => (int) $b->imported_count,
            'error' => $b->error, 'meta' => $b->meta,
            'created_by' => $b->user_id !== null ? (int) $b->user_id : null,
            'created_at' => $b->created_at?->toIso8601String(),
        ];
        if ($full) {
            $data['draft_questions'] = json_decode((string) $b->draft_questions, true) ?: [];
        }

        return $data;
    }
}
