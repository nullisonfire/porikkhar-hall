<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Support\AuditLogger;
use App\Support\ConfirmPassword;
use App\Support\QuestionCascade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin question bank CRUD + bulk JSON import.
 *
 * Unlike every student-facing serializer, admin serialization MAY include
 * `is_correct` on options — this controller sits behind auth + the
 * manage_questions / import_questions permissions. Never reuse it publicly.
 */
class AdminQuestionController extends Controller
{
    private const TYPES = ['single_choice', 'multiple_choice', 'true_false', 'mcq', 'single', 'multiple', 'numeric'];

    private const DIFFICULTIES = ['easy', 'medium', 'hard'];

    private const ACCESS_SCOPES = ['free', 'premium', 'paid', 'subscription', 'public', 'private'];

    private const STATUSES = ['draft', 'published', 'active', 'inactive', 'archived'];

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'track_id' => ['sometimes', 'integer', 'min:1'],
            'level_id' => ['sometimes', 'integer', 'min:1'],
            'subject_id' => ['sometimes', 'integer', 'min:1'],
            'chapter_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'string', 'max:50'],
            'difficulty' => ['sometimes', Rule::in(self::DIFFICULTIES)],
            'access_scope' => ['sometimes', 'string', 'max:50'],
            'status' => ['sometimes', 'string', 'max:50'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $query = Question::query()->with(['options', 'subject.level.track', 'chapter'])
            ->select('questions.*');

        // Track/level live on the subject ancestry, not the question row.
        if ($request->filled('track_id') || $request->filled('level_id')) {
            $query->join('subjects', 'subjects.id', '=', 'questions.subject_id')
                ->join('levels', 'levels.id', '=', 'subjects.level_id');
            if ($request->filled('level_id')) {
                $query->where('subjects.level_id', (int) $request->query('level_id'));
            }
            if ($request->filled('track_id')) {
                $query->where('levels.track_id', (int) $request->query('track_id'));
            }
        }

        foreach (['subject_id', 'chapter_id', 'type', 'difficulty', 'access_scope', 'status'] as $filter) {
            if ($request->filled($filter) && $this->hasColumn((new Question)->getTable(), $filter)) {
                $query->where('questions.'.$filter, $request->query($filter));
            }
        }

        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('search')).'%';
            $query->where(fn ($q) => $q->where('questions.body_en', 'like', $term)->orWhere('questions.body_bn', 'like', $term));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $sort = in_array($request->query('sort'), ['id', 'created_at', 'marks'], true)
            ? $request->query('sort') : 'id';
        $page = $query->orderBy('questions.'.$sort, $request->query('direction') === 'asc' ? 'asc' : 'desc')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn (Question $q) => $this->serialize($q))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateQuestion($request->all());

        $question = DB::transaction(function () use ($data) {
            $question = $this->createQuestion($data);
            $this->claimImage($data, $question);

            return $question;
        });

        AuditLogger::log($request, 'questions.created', Question::class, $question->getKey());

        return response()->json(['data' => $this->serialize($question->load(['options', 'subject.level.track', 'chapter']))], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $question = Question::query()->with(['options', 'subject.level.track', 'chapter'])->findOrFail($id);

        return response()->json(['data' => $this->serialize($question)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $question = Question::query()->findOrFail($id);
        $data = $this->validateQuestion($request->all(), creating: false, existing: $question);

        DB::transaction(function () use ($question, $data) {
            $question->forceFill($this->writableQuestion($data, creating: false))->save();
            $this->claimImage($data, $question);

            if (array_key_exists('options', $data) && is_array($data['options'])) {
                // Full option replacement keeps correctness unambiguous.
                QuestionOption::query()->where('question_id', $question->getKey())->delete();
                $this->createOptions($question, $data['options']);
            }
        });

        AuditLogger::log($request, 'questions.updated', Question::class, $question->getKey());

        return response()->json(['data' => $this->serialize($question->refresh()->load(['options', 'subject.level.track', 'chapter']))]);
    }

    /**
     * DELETE /admin/questions/{id}
     *
     * Default: an attempted question is archived (restore later via
     * PUT {status: published|active}); an unattempted one hard-deletes
     * (options/favourites/reports cascade). Force (`force=true` in body
     * or query, with current_password): root only, step-up confirmed —
     * but an attempted question blocks even force, because
     * attempt_questions rows are students' results history
     * (restrictOnDelete FK) and deleting the question would destroy
     * score/leaderboard integrity.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $question = Question::query()->findOrFail($id);
        $usage = $this->usage($id);

        if ($request->boolean('force')) {
            return $this->forceDestroy($request, $question, $usage);
        }

        if ($usage['attempts'] > 0) {
            $question->forceFill(['status' => 'archived'])->save();
            AuditLogger::log($request, 'questions.archived', Question::class, $id,
                ['usage' => $usage, 'counts' => $usage]);

            return response()->json([
                'status' => 'ok', 'archived' => true, 'deleted' => false, 'forced' => false,
                'usage' => $usage, 'counts' => $usage,
                'data' => array_merge($this->serialize($question->refresh()->load(['options', 'subject.level.track', 'chapter'])),
                    ['usage' => $usage, 'counts' => $usage]),
                'message_en' => 'Question was attempted, so it was archived instead of deleted.',
                'message_bn' => 'প্রশ্নটি ব্যবহৃত হওয়ায় মুছে না ফেলে আর্কাইভ করা হয়েছে।',
            ]);
        }

        $snapshot = $question->attributesToArray();
        DB::transaction(fn () => $this->hardDelete($question));
        AuditLogger::log($request, 'questions.deleted', Question::class, $id,
            ['usage' => $usage, 'counts' => $usage]);

        return response()->json([
            'status' => 'ok', 'archived' => false, 'deleted' => true, 'forced' => false,
            'usage' => $usage, 'counts' => $usage,
            'data' => array_merge($snapshot, ['usage' => $usage, 'counts' => $usage]),
            'message_en' => 'Deleted.', 'message_bn' => 'মুছে ফেলা হয়েছে।',
        ]);
    }

    /** @param array{attempts: int, favourites: int, reports: int} $usage */
    private function forceDestroy(Request $request, Question $question, array $usage): JsonResponse
    {
        $id = (int) $question->getKey();

        if (! ($request->user()?->isRoot() ?? false)) {
            throw new ApiException(
                'force_delete_forbidden', 403,
                'Only the root account can force-delete.',
                'শুধুমাত্র রুট অ্যাকাউন্ট জোরপূর্বক মুছতে পারে।',
                ['usage' => $usage, 'counts' => $usage],
            );
        }
        ConfirmPassword::assert($request);

        if ($usage['attempts'] > 0) {
            throw $this->forceBlocked($usage);
        }

        $snapshot = $question->attributesToArray();
        DB::transaction(function () use ($request, $question, $id, $usage): void {
            // Re-check inside the transaction: an attempt may have landed
            // between the usage count above and now.
            if (DB::table('attempt_questions')->where('question_id', $id)->exists()) {
                throw $this->forceBlocked($this->usage($id));
            }
            $this->hardDelete($question);
            AuditLogger::logStrict($request, 'questions.force_deleted', Question::class, $id,
                ['usage' => $usage, 'counts' => $usage]);
        });

        return response()->json([
            'status' => 'ok', 'archived' => false, 'deleted' => true, 'forced' => true,
            'usage' => $usage, 'counts' => $usage,
            'data' => array_merge($snapshot, ['usage' => $usage, 'counts' => $usage]),
            'message_en' => 'Question force-deleted.',
            'message_bn' => 'প্রশ্নটি জোরপূর্বক মুছে ফেলা হয়েছে।',
        ]);
    }

    /** @param array{attempts: int, favourites: int, reports: int} $usage */
    private function forceBlocked(array $usage): ApiException
    {
        return new ApiException(
            'force_delete_blocked_attempted', 409,
            'Cannot force-delete: students have already attempted this question. Archive it instead.',
            'জোরপূর্বক মোছা যাবে না: শিক্ষার্থীরা ইতিমধ্যে এই প্রশ্নে পরীক্ষা দিয়েছে। পরিবর্তে আর্কাইভ করুন।',
            ['usage' => $usage, 'counts' => $usage],
        );
    }

    /** @return array{attempts: int, favourites: int, reports: int} */
    private function usage(int $id): array
    {
        return [
            'attempts' => DB::table('attempt_questions')->where('question_id', $id)->count(),
            'favourites' => DB::table('favourites')->where('question_id', $id)->count(),
            'reports' => DB::table('question_reports')->where('question_id', $id)->count(),
        ];
    }

    /**
     * Hard delete with its cascade children (options/favourites/reports
     * are cascadeOnDelete FKs; deleting explicitly keeps this correct
     * even where FK enforcement is off). Caller guarantees no
     * attempt_questions rows (restrictOnDelete) and wraps in a
     * transaction.
     */
    private function hardDelete(Question $question): void
    {
        $id = $question->getKey();
        QuestionOption::query()->where('question_id', $id)->delete();
        DB::table('favourites')->where('question_id', $id)->delete();
        DB::table('question_reports')->where('question_id', $id)->delete();
        $question->delete();
    }

    /**
     * Bulk import. Body: { "questions": [...], "defaults": {...} },
     * { "items": [...], "defaults": {...} } or a bare JSON array.
     * `defaults` carries the cascade picked in the UI
     * (track_id/level_id/subject_id/chapter_id, each nullable): subject
     * and chapter defaults fill items that omit them, and every item's
     * explicit subject/chapter must belong to the selected track/level
     * (and to a selected default subject/chapter) or that item fails
     * with a per-index error. All-or-nothing.
     */
    public function import(Request $request): JsonResponse
    {
        $plan = $this->planImport($request);

        if ($plan['errors'] !== []) {
            throw ValidationException::withMessages($this->importErrorBag($plan['errors']));
        }

        $validated = $plan['validated'];
        [$ids, $reactivated] = DB::transaction(function () use ($validated) {
            $ids = [];
            foreach ($validated as $data) {
                $question = $this->createQuestion($data);
                $this->claimImage($data, $question);
                $ids[] = (int) $question->getKey();
            }

            return [$ids, $this->reactivateLiveAncestry($validated)];
        });

        $batch = \App\Models\ImportBatch::create([
            'user_id' => $request->user()->id, 'source' => 'json', 'status' => 'committed',
            'subject_id' => $plan['defaults']['subject_id'],
            'chapter_id' => $plan['defaults']['chapter_id'],
            'question_count' => count($ids),
            'imported_count' => count($ids),
            'meta' => [
                'question_ids' => $ids,
                'defaults' => $plan['defaults'],
                'resolved' => $plan['resolved'],
            ],
        ]);
        AuditLogger::log($request, 'questions.imported', Question::class, null,
            ['count' => count($ids), 'defaults' => $plan['defaults'], 'reactivated' => $reactivated]);

        return response()->json([
            'imported' => count($ids),
            'ids' => $ids,
            'import_batch_id' => (int) $batch->id,
            'preview' => false,
            'total' => $plan['total'],
            'valid' => $plan['valid'],
            'invalid' => $plan['invalid'],
            'defaults' => $plan['defaults'],
            'resolved' => $plan['resolved'],
            'reactivated' => $reactivated,
        ], 201);
    }

    /**
     * POST /admin/questions/import/preview — same payload and validation
     * as import(), zero writes. Always 200:
     * {preview:true,total,valid,invalid,errors:[{index,field,message,path}],
     *  defaults:{...},resolved:[{index,track_id,level_id,subject_id,chapter_id}]}
     */
    public function importPreview(Request $request): JsonResponse
    {
        $plan = $this->planImport($request);

        return response()->json([
            'preview' => true,
            'total' => $plan['total'],
            'valid' => $plan['valid'],
            'invalid' => $plan['invalid'],
            'errors' => $plan['errors'],
            'defaults' => $plan['defaults'],
            'resolved' => $plan['resolved'],
        ]);
    }

    /**
     * Shared import/preview planning: extract items + defaults, apply
     * defaults, resolve slugs, validate ancestry and each question.
     * Queries only — never writes.
     *
     * @return array{total: int, valid: int, invalid: int,
     *               errors: list<array{index: int, field: string, message: string, path: string}>,
     *               defaults: array<string, ?int>,
     *               resolved: list<array{index: int, track_id: ?int, level_id: ?int, subject_id: ?int, chapter_id: ?int}>,
     *               validated: array<int, array<string, mixed>>}
     */
    private function planImport(Request $request): array
    {
        $payload = $request->all();
        $isList = is_array($payload) && array_is_list($payload);
        $items = $isList ? $payload : ($payload['questions'] ?? $payload['items'] ?? null);
        [$defaults, $errors] = QuestionCascade::normalizeDefaults(
            $isList ? null : ($payload['defaults'] ?? null));

        $plan = [
            'total' => 0, 'valid' => 0, 'invalid' => 0,
            'errors' => $errors, 'defaults' => $defaults,
            'resolved' => [], 'validated' => [],
        ];

        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            $plan['errors'][] = QuestionCascade::error(-1, 'questions',
                'Provide a non-empty "questions" array.');

            return $plan;
        }
        $plan['total'] = count($items);
        if (strlen((string) json_encode($items)) > 2 * 1024 * 1024) {
            $plan['errors'][] = QuestionCascade::error(-1, 'questions',
                'Import payload is too large (max 2 MB).');
            $plan['invalid'] = $plan['total'];

            return $plan;
        }
        if (count($items) > 200) {
            $plan['errors'][] = QuestionCascade::error(-1, 'questions',
                'Import at most 200 questions at a time.');
            $plan['invalid'] = $plan['total'];

            return $plan;
        }

        foreach ($items as $index => $item) {
            if (! is_array($item) || array_is_list($item)) {
                $plan['errors'][] = [
                    'index' => $index, 'field' => 'questions',
                    'message' => 'Each question must be an object.',
                    'path' => "questions.{$index}",
                ];
                $plan['resolved'][] = ['index' => $index] + array_fill_keys(QuestionCascade::FIELDS, null);
                $plan['invalid']++;
                continue;
            }

            [$prepared, $resolved, $itemErrors] = $this->prepareImportItem($item, $defaults);
            $plan['resolved'][] = ['index' => $index] + $resolved;

            try {
                $validated = $this->validateQuestion($prepared);
            } catch (ValidationException $e) {
                $validated = null;
                foreach ($e->errors() as $field => $messages) {
                    // One message per field per item: the cascade
                    // message (added first) is the actionable one.
                    if (! isset($itemErrors[$field])) {
                        $itemErrors[$field] = $messages[0];
                    }
                }
            }

            if ($itemErrors !== []) {
                foreach ($itemErrors as $field => $message) {
                    $plan['errors'][] = QuestionCascade::error($index, $field, $message);
                }
                $plan['invalid']++;
                continue;
            }
            $plan['validated'][$index] = $validated;
            $plan['valid']++;
        }

        // Incoherent defaults invalidate the whole payload even if an
        // item somehow slipped past the per-item checks.
        if ($errors !== []) {
            $plan['invalid'] = $plan['total'];
            $plan['valid'] = 0;
            $plan['validated'] = [];
        }

        return $plan;
    }

    /**
     * Apply defaults + slug resolution to one import item and check its
     * cascade against the selected defaults.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, ?int>  $defaults
     * @return array{0: array<string, mixed>, 1: array<string, ?int>, 2: array<string, string>}
     *         [prepared item for validateQuestion, resolved cascade, field => message]
     */
    private function prepareImportItem(array $item, array $defaults): array
    {
        $errors = [];
        $prepared = $item;

        // Explicit cascade ids on the item (track/level are check-only,
        // never stored). Non-integer ids are left for validateQuestion
        // to reject; they simply do not participate in ancestry checks.
        $explicit = [];
        foreach (QuestionCascade::FIELDS as $field) {
            $explicit[$field] = array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== ''
                ? QuestionCascade::positiveInt($item[$field])
                : null;
            if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== ''
                && $explicit[$field] === null) {
                $errors[$field] = "{$field} must be a positive integer.";
            }
        }

        // Selected defaults are a constraint, not a suggestion: an
        // explicit track/level that disagrees with the picker fails.
        foreach (['track_id', 'level_id'] as $field) {
            if ($explicit[$field] !== null && $defaults[$field] !== null
                && $explicit[$field] !== $defaults[$field]) {
                $errors[$field] = "Question {$field} does not match the selected "
                    .str_replace('_id', '', $field).'.';
            }
        }
        $trackId = $defaults['track_id'] ?? $explicit['track_id'];
        $levelId = $defaults['level_id'] ?? $explicit['level_id'];

        // --- Subject: explicit id, slug, chapter ancestry, then default.
        $subjectId = $explicit['subject_id'];
        $subjectSlug = isset($item['subject_slug']) && is_string($item['subject_slug'])
            ? trim($item['subject_slug']) : null;
        if ($subjectSlug !== null && $subjectSlug !== '') {
            if ($subjectId !== null) {
                $slugOf = DB::table('subjects')->where('id', $subjectId)->value('slug');
                if ($slugOf !== null && $slugOf !== $subjectSlug) {
                    $errors['subject_slug'] = 'subject_slug does not match subject_id.';
                }
            } else {
                [$subjectId, $slugError] = QuestionCascade::resolveSubjectSlug($subjectSlug, $levelId, $trackId);
                if ($slugError !== null) {
                    $errors['subject_slug'] = $slugError;
                }
            }
        }

        // --- Chapter: explicit id, slug (scoped by subject), then default.
        $chapterId = $explicit['chapter_id'];
        $chapterSlug = isset($item['chapter_slug']) && is_string($item['chapter_slug'])
            ? trim($item['chapter_slug']) : null;
        if ($chapterSlug !== null && $chapterSlug !== '') {
            if ($chapterId !== null) {
                $slugOf = DB::table('chapters')->where('id', $chapterId)->value('slug');
                if ($slugOf !== null && $slugOf !== $chapterSlug) {
                    $errors['chapter_slug'] = 'chapter_slug does not match chapter_id.';
                }
            } else {
                [$chapterId, $slugError] = QuestionCascade::resolveChapterSlug(
                    $chapterSlug, $subjectId ?? $defaults['subject_id'], $levelId, $trackId);
                if ($slugError !== null) {
                    $errors['chapter_slug'] = $slugError;
                }
            }
        }

        // A known chapter pins the subject when the item omitted it.
        if ($subjectId === null && $chapterId !== null && ! isset($errors['subject_slug'])) {
            $subjectId = QuestionCascade::chapterAncestry($chapterId)['subject_id'] ?? null;
        }
        // Defaults fill only what the item (and its slugs) left blank:
        // a failed slug resolution must not silently fall back.
        if ($subjectId === null && ($subjectSlug === null || $subjectSlug === '')) {
            $subjectId = $defaults['subject_id'];
        }
        if ($chapterId === null && ($chapterSlug === null || $chapterSlug === '')) {
            $chapterId = $defaults['chapter_id'];
            if ($subjectId === null && $chapterId !== null) {
                $subjectId = QuestionCascade::chapterAncestry($chapterId)['subject_id'] ?? null;
            }
        }

        // Explicit subject/chapter must sit inside the selected cascade.
        if ($subjectId !== null && $defaults['subject_id'] !== null
            && $subjectId !== $defaults['subject_id'] && ! isset($errors['subject_id'])) {
            $errors['subject_id'] = 'Subject does not match the selected subject.';
        }
        if ($chapterId !== null && $defaults['chapter_id'] !== null
            && $chapterId !== $defaults['chapter_id'] && ! isset($errors['chapter_id'])) {
            $errors['chapter_id'] = 'Chapter does not match the selected chapter.';
        }
        foreach (QuestionCascade::check($trackId, $levelId, $subjectId, $chapterId) as $field => $message) {
            // Attribute ancestry failures to the item field that broke
            // the cascade; defaults-level incoherence is already
            // reported globally and must not be re-blamed per item
            // unless the item's own subject/chapter is outside it.
            if ($field === 'level_id' && $subjectId === null && $chapterId === null) {
                continue;
            }
            $errors[$field] ??= $message;
        }

        // Resolved cascade for the response: picker wins, else the
        // item, else derived from subject ancestry.
        $ancestry = $subjectId !== null ? QuestionCascade::subjectAncestry($subjectId) : null;
        $resolved = [
            'track_id' => $trackId ?? $ancestry['track_id'] ?? null,
            'level_id' => $levelId ?? $ancestry['level_id'] ?? null,
            'subject_id' => $subjectId,
            'chapter_id' => $chapterId,
        ];

        // Prepared item: resolved ids in, slugs out, picker track/level
        // attached so validateQuestion re-checks the full ancestry.
        unset($prepared['subject_slug'], $prepared['chapter_slug'],
            $prepared['track_slug'], $prepared['level_slug']);
        if ($subjectId !== null) {
            $prepared['subject_id'] = $subjectId;
        }
        if ($chapterId !== null) {
            $prepared['chapter_id'] = $chapterId;
        } elseif (array_key_exists('chapter_id', $item) && $item['chapter_id'] === null) {
            $prepared['chapter_id'] = null;
        }
        $prepared['track_id'] = $explicit['track_id'] ?? $defaults['track_id'];
        $prepared['level_id'] = $explicit['level_id'] ?? $defaults['level_id'];
        if ($prepared['track_id'] === null) {
            unset($prepared['track_id']);
        }
        if ($prepared['level_id'] === null) {
            unset($prepared['level_id']);
        }

        return [$prepared, $resolved, $errors];
    }

    /**
     * Preview error list -> ValidationException bag for import():
     * questions.{i}.{field} per item, defaults.{field} for defaults.
     *
     * @param  list<array{index: int, field: string, message: string, path: string}>  $errors
     * @return array<string, list<string>>
     */
    private function importErrorBag(array $errors): array
    {
        $bag = [];
        foreach ($errors as $error) {
            $bag[$error['path']][] = $error['message'];
        }

        return $bag;
    }

    /** POST /admin/questions/bulk-status */
    public function bulkStatus(Request $request): JsonResponse
    {
        $v = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);
        $updated = Question::query()->whereIn('id', $v['ids'])->update(['status' => $v['status']]);
        AuditLogger::log($request, 'questions.bulk_status', Question::class, null,
            ['status' => $v['status'], 'updated' => $updated]);

        return response()->json(['status' => 'ok', 'updated' => $updated,
            'message_en' => 'Questions updated.', 'message_bn' => 'প্রশ্ন হালনাগাদ হয়েছে।']);
    }

    // ------------------------------------------------------------------

    /**
     * Resolve track/level/subject/chapter slugs in a create/update
     * payload to ids (scoped by the supplied ancestors; ambiguous or
     * unknown slugs are validation errors, never guesses). Import items
     * arrive here already resolved by prepareImportItem().
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolveCascadeSlugs(array $input, bool $creating): array
    {
        $errors = [];
        $slug = fn (string $field): ?string => isset($input[$field]) && is_string($input[$field])
            && trim($input[$field]) !== '' ? trim($input[$field]) : null;

        if (($trackSlug = $slug('track_slug')) !== null) {
            $ids = DB::table('tracks')->where('slug', $trackSlug)->pluck('id')
                ->map(fn ($id) => (int) $id)->all();
            if (count($ids) !== 1) {
                $errors['track_slug'] = [count($ids) === 0
                    ? "No track with slug \"{$trackSlug}\" exists."
                    : "Track slug \"{$trackSlug}\" matches multiple tracks; use track_id."];
            } elseif (! empty($input['track_id']) && (int) $input['track_id'] !== $ids[0]) {
                $errors['track_slug'] = ['track_slug does not match track_id.'];
            } else {
                $input['track_id'] = $ids[0];
            }
        }

        if (($levelSlug = $slug('level_slug')) !== null) {
            $query = DB::table('levels')->where('slug', $levelSlug);
            if (! empty($input['track_id'])) {
                $query->where('track_id', (int) $input['track_id']);
            }
            $ids = $query->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($ids) !== 1) {
                $errors['level_slug'] = [count($ids) === 0
                    ? "No level with slug \"{$levelSlug}\" exists in the selected track."
                    : "Level slug \"{$levelSlug}\" matches multiple levels; select a track or use level_id."];
            } elseif (! empty($input['level_id']) && (int) $input['level_id'] !== $ids[0]) {
                $errors['level_slug'] = ['level_slug does not match level_id.'];
            } else {
                $input['level_id'] = $ids[0];
            }
        }

        $trackId = QuestionCascade::positiveInt($input['track_id'] ?? null);
        $levelId = QuestionCascade::positiveInt($input['level_id'] ?? null);

        if (($subjectSlug = $slug('subject_slug')) !== null) {
            if (! empty($input['subject_id'])) {
                $slugOf = DB::table('subjects')->where('id', (int) $input['subject_id'])->value('slug');
                if ($slugOf !== null && $slugOf !== $subjectSlug) {
                    $errors['subject_slug'] = ['subject_slug does not match subject_id.'];
                }
            } else {
                [$subjectId, $slugError] = QuestionCascade::resolveSubjectSlug($subjectSlug, $levelId, $trackId);
                if ($slugError !== null) {
                    $errors['subject_slug'] = [$slugError];
                } else {
                    $input['subject_id'] = $subjectId;
                }
            }
        }

        if (($chapterSlug = $slug('chapter_slug')) !== null) {
            if (! empty($input['chapter_id'])) {
                $slugOf = DB::table('chapters')->where('id', (int) $input['chapter_id'])->value('slug');
                if ($slugOf !== null && $slugOf !== $chapterSlug) {
                    $errors['chapter_slug'] = ['chapter_slug does not match chapter_id.'];
                }
            } else {
                [$chapterId, $slugError] = QuestionCascade::resolveChapterSlug(
                    $chapterSlug,
                    QuestionCascade::positiveInt($input['subject_id'] ?? null),
                    $levelId,
                    $trackId,
                );
                if ($slugError !== null) {
                    $errors['chapter_slug'] = [$slugError];
                } else {
                    $input['chapter_id'] = $chapterId;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // A chapter pins its subject on create when subject was omitted.
        if ($creating && empty($input['subject_id']) && ! empty($input['chapter_id'])) {
            $subjectId = QuestionCascade::chapterAncestry((int) $input['chapter_id'])['subject_id'] ?? null;
            if ($subjectId !== null) {
                $input['subject_id'] = $subjectId;
            }
        }

        return $input;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateQuestion(array $input, bool $creating = true, ?Question $existing = null): array
    {
        $input = $this->resolveCascadeSlugs($input, $creating);
        $req = $creating ? 'required' : 'sometimes';
        // Merged type (V-8): PATCH type alone is judged with stored fields.
        $mergedType = (string) ($input['type'] ?? $existing?->type ?? 'single_choice');

        $validator = Validator::make($input, [
            // track_id/level_id are check-only cascade picks: validated
            // against the subject ancestry, never stored on the question.
            'track_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('tracks', 'id')],
            'level_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('levels', 'id')],
            'track_slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'level_slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subject_id' => [$req, 'integer', 'min:1', Rule::exists('subjects', 'id')],
            'subject_slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'chapter_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('chapters', 'id')],
            'chapter_slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => [$creating ? 'sometimes' : 'sometimes', Rule::in(self::TYPES)],
            'difficulty' => ['sometimes', Rule::in(self::DIFFICULTIES)],
            'access_scope' => ['sometimes', Rule::in(self::ACCESS_SCOPES)],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'body_bn' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'explanation_en' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'explanation_bn' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'marks' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'numeric_answer' => ['sometimes', 'nullable', 'numeric'],
            'image_attachment_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:attachments,id'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'regex:/^(https:\/\/|\/)[^\s]*$/'],
            'source' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:64'],
            'negative_marks' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            // Choice questions need at least 2 options (V-8: 0-option MCQ
            // entered the bank before); true_false exactly 2 (below).
            'options' => [$mergedType === 'numeric' ? 'sometimes' : $req, 'array',
                'min:'.($mergedType === 'numeric' ? 0 : 2), 'max:10'],
            'options.*.body_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.body_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.body' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.is_correct' => ['required_with:options', 'boolean'],
            'options.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        $validator->after(function ($validator) use ($input, $creating, $existing, $mergedType) {
            if ($creating) {
                $hasBody = collect(['body_en', 'body_bn'])
                    ->contains(fn ($k) => isset($input[$k]) && trim((string) $input[$k]) !== '');
                if (! $hasBody) {
                    $validator->errors()->add('body_en', 'A question body (English or Bangla) is required.');
                }
            }

            // Chapter must belong to the subject — merged coherence
            // (V-8): PATCH chapter_id alone is checked vs stored subject,
            // and PATCH subject_id alone vs stored chapter.
            $mergedSubject = $input['subject_id'] ?? $existing?->subject_id;
            $mergedChapter = array_key_exists('chapter_id', $input)
                ? $input['chapter_id'] : $existing?->chapter_id;
            if (! empty($mergedChapter) && ! empty($mergedSubject)) {
                $chapterSubject = DB::table('chapters')->where('id', $mergedChapter)->value('subject_id');
                if ($chapterSubject !== null && (int) $chapterSubject !== (int) $mergedSubject) {
                    $validator->errors()->add('chapter_id', 'Chapter does not belong to the subject.');
                }
            }
            // Full cascade coherence: a supplied track/level pick must
            // contain the merged subject/chapter (chapter -> subject ->
            // level -> track), on create, update and import alike.
            $cascadeTrack = QuestionCascade::positiveInt($input['track_id'] ?? null);
            $cascadeLevel = QuestionCascade::positiveInt($input['level_id'] ?? null);
            if ($cascadeTrack !== null || $cascadeLevel !== null) {
                $checkSubject = QuestionCascade::positiveInt($mergedSubject);
                $checkChapter = QuestionCascade::positiveInt($mergedChapter);
                foreach (QuestionCascade::check($cascadeTrack, $cascadeLevel, $checkSubject, $checkChapter) as $field => $message) {
                    // Existence is the exists: rule's job, and the
                    // chapter/subject pair is reported just above.
                    if (str_contains($message, 'does not exist')
                        || $message === 'Chapter does not belong to the subject.') {
                        continue;
                    }
                    if (! $validator->errors()->has($field)) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
            // Numeric needs an answer in merged state (PATCH-to-numeric too).
            $mergedNumeric = array_key_exists('numeric_answer', $input)
                ? $input['numeric_answer'] : $existing?->numeric_answer;
            if ($mergedType === 'numeric' && ($mergedNumeric === null || $mergedNumeric === '')) {
                $validator->errors()->add('numeric_answer', 'Numeric questions need numeric_answer.');
            }
            // Choice type needs >=2 options in merged state.
            if ($mergedType !== 'numeric' && ! array_key_exists('options', $input) && $existing !== null
                && $existing->options()->count() < 2) {
                $validator->errors()->add('options', 'Choice questions need at least two options.');
            }
            if ($mergedType === 'true_false' && isset($input['options'])
                && is_array($input['options']) && count($input['options']) !== 2) {
                $validator->errors()->add('options', 'True/false questions need exactly two options.');
            }
            // Image attachment scope (V-7/V-8): own (or content-manager),
            // question_image purpose, verified, unused or already this
            // question's image. Cross-purpose reuse is blocked.
            if (! empty($input['image_attachment_id'])) {
                $att = DB::table('attachments')->where('id', (int) $input['image_attachment_id'])->first();
                $actor = auth()->user();
                $ownOrManager = $att !== null && $actor !== null
                    && ((int) $att->user_id === (int) $actor->id
                        || $actor->isRoot() || $actor->hasPermission('manage_content'));
                $unusedOrMine = $att !== null && ($att->used_at === null
                    || ($existing !== null && $att->linked_to === 'question:'.$existing->id));
                if ($att === null || $att->purpose !== 'question_image'
                    || $att->status !== 'verified' || ! $ownOrManager || ! $unusedOrMine) {
                    $validator->errors()->add('image_attachment_id', 'Image must be your verified question image and not already used elsewhere.');
                }
            }

            $options = $input['options'] ?? null;
            if (is_array($options) && $options !== []) {
                foreach ($options as $i => $option) {
                    $hasText = is_array($option) && collect(['body_en', 'body_bn', 'text_en', 'text_bn', 'body', 'text'])
                        ->contains(fn ($k) => isset($option[$k]) && trim((string) $option[$k]) !== '');
                    if (! $hasText) {
                        $validator->errors()->add("options.{$i}.body_en", 'Each option needs text (English or Bangla).');
                    }
                }

                $correct = collect($options)->filter(fn ($o) => is_array($o) && filter_var($o['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN))->count();
                $type = $mergedType;

                if ($correct === 0) {
                    $validator->errors()->add('options', 'At least one option must be correct.');
                }
                if (in_array($type, ['single_choice', 'mcq', 'single', 'true_false'], true) && $correct > 1) {
                    $validator->errors()->add('options', 'A single-choice question must have exactly one correct option.');
                }
            }
        });

        return $validator->validate();
    }

    /** Atomically claim the question image for this question (V-7). */
    private function claimImage(array $data, Question $question): void
    {
        if (! empty($data['image_attachment_id'])
            && ! \App\Models\Attachment::claim(
                (int) $data['image_attachment_id'], null, 'question_image',
                'question:'.$question->getKey())) {
            throw ValidationException::withMessages([
                'image_attachment_id' => 'This image was already used elsewhere.',
            ]);
        }
    }

    /** @param array<string, mixed> $data */
    /**
     * Publishing into deactivated taxonomy must not silently produce
     * questions the exam pool excludes: taxonomy rows are deactivated
     * (not deleted) when an in-use delete is attempted, so a later
     * published import into them reactivates the ancestry chain and
     * reports what it revived. Draft imports change nothing.
     *
     * @param  array<int, array<string, mixed>>  $validated
     * @return array{tracks: int, levels: int, subjects: int, chapters: int}
     */
    private function reactivateLiveAncestry(array $validated): array
    {
        $subjectIds = [];
        $chapterIds = [];
        foreach ($validated as $data) {
            if (! in_array($data['status'] ?? 'draft', Question::LIVE_STATUSES, true)) {
                continue;
            }
            if (! empty($data['subject_id'])) {
                $subjectIds[] = (int) $data['subject_id'];
            }
            if (! empty($data['chapter_id'])) {
                $chapterIds[] = (int) $data['chapter_id'];
            }
        }
        $subjectIds = array_values(array_unique($subjectIds));
        $chapterIds = array_values(array_unique($chapterIds));
        if ($subjectIds === [] && $chapterIds === []) {
            return ['tracks' => 0, 'levels' => 0, 'subjects' => 0, 'chapters' => 0];
        }
        if ($chapterIds !== []) {
            $subjectIds = array_values(array_unique(array_merge(
                $subjectIds,
                DB::table('chapters')->whereIn('id', $chapterIds)->pluck('subject_id')
                    ->map(fn ($id) => (int) $id)->all(),
            )));
        }
        $levelIds = DB::table('subjects')->whereIn('id', $subjectIds)->pluck('level_id')
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $trackIds = DB::table('levels')->whereIn('id', $levelIds)->pluck('track_id')
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $revive = fn (string $table, array $ids): int => $ids === [] ? 0
            : DB::table($table)->whereIn('id', $ids)->where('is_active', false)
                ->update(['is_active' => true, 'updated_at' => now()]);

        return [
            'tracks' => $revive('tracks', $trackIds),
            'levels' => $revive('levels', $levelIds),
            'subjects' => $revive('subjects', $subjectIds),
            'chapters' => $revive('chapters', $chapterIds),
        ];
    }

    private function createQuestion(array $data): Question
    {
        $question = new Question;
        $attributes = $this->writableQuestion($data);
        if ($this->hasColumn($question->getTable(), 'created_by') && auth()->id() !== null) {
            $attributes['created_by'] = auth()->id();
        }
        $question->forceFill($attributes)->save();
        $this->createOptions($question, $data['options'] ?? []);

        return $question;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function writableQuestion(array $data, bool $creating = true): array
    {
        unset($data['options'], $data['track_id'], $data['level_id'],
            $data['track_slug'], $data['level_slug'],
            $data['subject_slug'], $data['chapter_slug']);
        if ($creating) {
            // Defaults on create only: PATCH must never reset fields (S-40).
            $data += [
                'type' => 'single_choice',
                'difficulty' => 'medium',
                'access_scope' => 'free',
                'status' => 'draft',
                'marks' => 1,
                'negative_marks' => 0,
            ];
        }

        $table = (new Question)->getTable();

        return array_filter($data, fn ($key) => $this->hasColumn($table, $key), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<array<string, mixed>> $options */
    private function createOptions(Question $question, array $options): void
    {
        $table = (new QuestionOption)->getTable();

        foreach (array_values($options) as $index => $option) {
            $attributes = [
                'question_id' => $question->getKey(),
                'body_en' => $option['body_en'] ?? $option['text_en'] ?? $option['body'] ?? $option['text'] ?? null,
                'body_bn' => $option['body_bn'] ?? $option['text_bn'] ?? null,
                'text_en' => $option['text_en'] ?? $option['body_en'] ?? $option['text'] ?? $option['body'] ?? null,
                'text_bn' => $option['text_bn'] ?? $option['body_bn'] ?? null,
                'body' => $option['body'] ?? $option['body_en'] ?? $option['text'] ?? null,
                'text' => $option['text'] ?? $option['text_en'] ?? $option['body'] ?? null,
                'is_correct' => filter_var($option['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'sort_order' => $option['sort_order'] ?? $index,
            ];

            // Keep only existing columns, and at most one alias per concept
            // is unnecessary: writing both body_en and text_en is harmless
            // if both columns genuinely exist.
            $attributes = array_filter(
                $attributes,
                fn ($key) => $this->hasColumn($table, $key),
                ARRAY_FILTER_USE_KEY,
            );

            $model = new QuestionOption;
            $model->forceFill($attributes)->save();
        }
    }

    /**
     * Admin shape: includes is_correct. Never use for students.
     * track/level ids and names are derived via subject ancestry so
     * the editor cascade can prefill from any question payload.
     */
    private function serialize(Question $question): array
    {
        $question->loadMissing(['subject.level.track', 'chapter']);
        $data = $question->attributesToArray();
        $subject = $question->subject;
        $level = $subject?->level;
        $track = $level?->track;
        $chapter = $question->chapter;
        $data['track_id'] = $track !== null ? (int) $track->id : null;
        $data['level_id'] = $level !== null ? (int) $level->id : null;
        $data['track_name_en'] = $track?->name_en;
        $data['track_name_bn'] = $track?->name_bn;
        $data['level_name_en'] = $level?->name_en;
        $data['level_name_bn'] = $level?->name_bn;
        $data['subject_name_en'] = $subject?->name_en;
        $data['subject_name_bn'] = $subject?->name_bn;
        $data['chapter_name_en'] = $chapter?->name_en;
        $data['chapter_name_bn'] = $chapter?->name_bn;
        $options = $question->relationLoaded('options')
            ? $question->options
            : $question->options()->get();

        $data['options'] = $options
            ->sortBy(fn ($o) => $o->sort_order ?? $o->id)
            ->map(fn (QuestionOption $o) => $o->attributesToArray())
            ->values()
            ->all();

        return $data;
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            return Schema::hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }
}
