<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Support\AuditLogger;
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
    private const TYPES = ['single_choice', 'multiple_choice', 'true_false', 'mcq', 'single', 'multiple'];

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
        $page = $query->orderByDesc('id')->paginate($perPage);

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

        $question = DB::transaction(fn () => $this->createQuestion($data));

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
        $data = $this->validateQuestion($request->all(), creating: false);

        DB::transaction(function () use ($question, $data) {
            $question->forceFill($this->writableQuestion($data))->save();

            if (array_key_exists('options', $data) && is_array($data['options'])) {
                // Full option replacement keeps correctness unambiguous.
                QuestionOption::query()->where('question_id', $question->getKey())->delete();
                $this->createOptions($question, $data['options']);
            }
        });

        AuditLogger::log($request, 'questions.updated', Question::class, $question->getKey());

        return response()->json(['data' => $this->serialize($question->refresh()->load('options'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $question = Question::query()->findOrFail($id);

        DB::transaction(function () use ($question) {
            QuestionOption::query()->where('question_id', $question->getKey())->delete();
            $question->delete();
        });

        AuditLogger::log($request, 'questions.deleted', Question::class, $id);

        return response()->json(['status' => 'ok', 'message_en' => 'Deleted.', 'message_bn' => 'মুছে ফেলা হয়েছে।']);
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

        if (count($items) > 500) {
            throw ValidationException::withMessages([
                'questions' => ['Import at most 500 questions at a time.'],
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
                $ids[] = $this->createQuestion($data)->getKey();
            }

            return $ids;
        });

        AuditLogger::log($request, 'questions.imported', Question::class, null, ['count' => count($ids)]);

        return response()->json([
            'imported' => count($ids),
            'ids' => $ids,
        ], 201);
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateQuestion(array $input, bool $creating = true): array
    {
        $req = $creating ? 'required' : 'sometimes';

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
            'negative_marks' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'options' => [$req, 'array', 'min:2', 'max:10'],
            'options.*.body_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.body_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.body' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'options.*.is_correct' => ['required_with:options', 'boolean'],
            'options.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        $validator->after(function ($validator) use ($input, $creating) {
            if ($creating) {
                $hasBody = collect(['body_en', 'body_bn'])
                    ->contains(fn ($k) => isset($input[$k]) && trim((string) $input[$k]) !== '');
                if (! $hasBody) {
                    $validator->errors()->add('body_en', 'A question body (English or Bangla) is required.');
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
                $type = (string) ($input['type'] ?? 'single_choice');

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
    private function writableQuestion(array $data): array
    {
        unset($data['options']);
        $data += [
            'type' => 'single_choice',
            'difficulty' => 'medium',
            'access_scope' => 'free',
            'status' => 'draft',
            'marks' => 1,
            'negative_marks' => 0,
        ];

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
