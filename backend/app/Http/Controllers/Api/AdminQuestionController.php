<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Support\AuditLogger;
use App\Support\ConfirmPassword;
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
            'subject_id' => ['sometimes', 'integer', 'min:1'],
            'chapter_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'string', 'max:50'],
            'difficulty' => ['sometimes', Rule::in(self::DIFFICULTIES)],
            'access_scope' => ['sometimes', 'string', 'max:50'],
            'status' => ['sometimes', 'string', 'max:50'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $query = Question::query()->with('options');

        foreach (['subject_id', 'chapter_id', 'type', 'difficulty', 'access_scope', 'status'] as $filter) {
            if ($request->filled($filter) && $this->hasColumn((new Question)->getTable(), $filter)) {
                $query->where($filter, $request->query($filter));
            }
        }

        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('search')).'%';
            $query->where(fn ($q) => $q->where('body_en', 'like', $term)->orWhere('body_bn', 'like', $term));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $sort = in_array($request->query('sort'), ['id', 'created_at', 'marks'], true)
            ? $request->query('sort') : 'id';
        $page = $query->orderBy($sort, $request->query('direction') === 'asc' ? 'asc' : 'desc')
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

        return response()->json(['data' => $this->serialize($question->load('options'))], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $question = Question::query()->with('options')->findOrFail($id);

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

        return response()->json(['data' => $this->serialize($question->refresh()->load('options'))]);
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
                'data' => array_merge($this->serialize($question->refresh()->load('options')),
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
     * Bulk import. Body: { "questions": [ {...}, ... ] } or a bare JSON
     * array. All-or-nothing: any invalid item aborts the whole import with
     * per-index errors, so the bank never ends up half-imported.
     */
    public function import(Request $request): JsonResponse
    {
        $payload = $request->all();
        $items = array_is_list($payload) ? $payload : ($payload['questions'] ?? null);

        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages([
                'questions' => ['Provide a non-empty "questions" array.'],
            ]);
        }

        if (strlen((string) json_encode($items)) > 2 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'questions' => ['Import payload is too large (max 2 MB).'],
            ]);
        }
        if (count($items) > 200) {
            throw ValidationException::withMessages([
                'questions' => ['Import at most 200 questions at a time.'],
            ]);
        }

        $validated = [];
        $errors = [];
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                $errors["questions.{$index}"] = ['Each question must be an object.'];
                continue;
            }
            try {
                $validated[$index] = $this->validateQuestion($item);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors["questions.{$index}.{$field}"] = $messages;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $ids = DB::transaction(function () use ($validated) {
            $ids = [];
            foreach ($validated as $data) {
                $question = $this->createQuestion($data);
                $this->claimImage($data, $question);
                $ids[] = $question->getKey();
            }

            return $ids;
        });

        \App\Models\ImportBatch::create([
            'user_id' => $request->user()->id, 'source' => 'json', 'status' => 'committed',
            'question_count' => count($ids),
            'meta' => ['question_ids' => $ids],
        ]);
        AuditLogger::log($request, 'questions.imported', Question::class, null, ['count' => count($ids)]);

        return response()->json([
            'imported' => count($ids),
            'ids' => $ids,
        ], 201);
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

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateQuestion(array $input, bool $creating = true, ?Question $existing = null): array
    {
        $req = $creating ? 'required' : 'sometimes';
        // Merged type (V-8): PATCH type alone is judged with stored fields.
        $mergedType = (string) ($input['type'] ?? $existing?->type ?? 'single_choice');

        $validator = Validator::make($input, [
            'subject_id' => [$req, 'integer', 'min:1', Rule::exists('subjects', 'id')],
            'chapter_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('chapters', 'id')],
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
        unset($data['options']);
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

    /** Admin shape: includes is_correct. Never use for students. */
    private function serialize(Question $question): array
    {
        $data = $question->attributesToArray();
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
