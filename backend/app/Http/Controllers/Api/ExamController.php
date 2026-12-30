<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Favourite;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionReport;
use App\Services\ExamService;
use App\Support\ExamSerializer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Student exam endpoints. Ownership failures are 404 (never 403) so
 * attempt/question existence is not leaked. Question payloads are the
 * safe serialization from ExamService: no correct answers or
 * explanations before grading.
 */
class ExamController extends Controller
{
    public function __construct(private readonly ExamService $exams) {}

    /** POST /exams/attempts — start an attempt (server picks questions). */
    public function storeAttempt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['nullable', Rule::in(['practice', 'adhoc', 'scheduled', 'model_test'])],
            'exam_id' => ['nullable', 'integer', 'min:1'],
            'level_id' => ['nullable', 'integer', 'min:1'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1'],
            'chapter_ids' => ['nullable', 'array', 'max:100'],
            'chapter_ids.*' => ['integer', 'min:1'],
            'exclude_mastered' => ['sometimes', 'boolean'],
            'only_wrong' => ['sometimes', 'boolean'],
            'only_favourites' => ['sometimes', 'boolean'],
            'negative_marking' => ['sometimes', 'boolean'],
            'randomize' => ['sometimes', 'boolean'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:200'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);

        $attempt = $this->exams->startAttempt($request->user(), $validated);

        return response()->json(['attempt' => $this->exams->serializeAttempt($attempt)], 201);
    }

    /** GET /exams/attempts/{id} — resume, or review once graded. */
    public function showAttempt(Request $request, int $id): JsonResponse
    {
        $attempt = $this->ownAttempt($request, $id);
        $attempt = $this->exams->expireIfNeeded($attempt);

        return response()->json(['attempt' => $this->exams->serializeAttempt($attempt)]);
    }

    /** POST /exams/attempts/{id}/autosave */
    public function autosave(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'answers' => ['required', 'array', 'max:200'],
            'answers.*.question_id' => ['required', 'integer', 'min:1'],
            'answers.*.selected_option_ids' => ['nullable', 'array', 'max:20'],
            'answers.*.selected_option_ids.*' => ['integer', 'min:1'],
            'answers.*.numeric_answer' => ['nullable', 'numeric'],
            'answers.*.flagged' => ['nullable', 'boolean'],
            'current_index' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $attempt = $this->ownAttempt($request, $id);
        $attempt = $this->exams->autosave($attempt, $validated['answers'], $validated['current_index'] ?? null);

        return response()->json([
            'attempt' => $this->exams->serializeSummary($attempt),
            'saved_at' => now()->toIso8601String(),
            'server_now' => now()->toIso8601String(),
        ]);
    }

    /** POST /exams/attempts/{id}/submit — idempotent grading. */
    public function submit(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $attempt = $this->ownAttempt($request, $id);
        $attempt = $this->exams->submit($attempt, $validated['idempotency_key'] ?? null);

        return response()->json(['attempt' => $this->exams->serializeAttempt($attempt)]);
    }

    /**
     * POST /exams/attempts/{id}/practice-check {question_id}
     * Instant reveal in PRACTICE mode only: attempt must be own, mode
     * practice, question in attempt and already answered (autosaved).
     * Never available for scheduled/model/adhoc exam attempts.
     */
    public function practiceCheck(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['question_id' => ['required', 'integer', 'min:1']]);
        $attempt = $this->ownAttempt($request, $id);
        if ($attempt->mode !== 'practice') {
            throw new ApiException('practice_check_unavailable', 403,
                'Instant check is only available in practice mode.',
                'তাৎক্ষণিক যাচাই শুধু অনুশীলন মোডে পাওয়া যায়।');
        }
        $aq = \App\Models\AttemptQuestion::query()
            ->where('attempt_id', $attempt->id)
            ->where('question_id', $validated['question_id'])->first();
        if ($aq === null) {
            throw new ApiException('question_not_found', 404, 'Question not found.', 'প্রশ্নটি পাওয়া যায়নি।');
        }
        $selected = is_array($aq->selected_option_ids) ? $aq->selected_option_ids : [];
        if ($selected === [] && $aq->numeric_answer === null) {
            throw new ApiException('question_not_answered', 422,
                'Answer the question before checking.', 'যাচাইয়ের আগে প্রশ্নের উত্তর দিন।');
        }
        $question = Question::query()->find($aq->question_id);
        $correctIds = is_array($aq->correct_option_ids) && $aq->correct_option_ids !== []
            ? array_map('intval', $aq->correct_option_ids)
            : QuestionOption::query()->where('question_id', $aq->question_id)
                ->where('is_correct', true)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $type = (string) ($aq->question_type ?? $question?->type ?? 'single_choice');
        $result = \App\Services\ScoringService::evaluate(
            $type, $correctIds, $selected, $aq->numeric_answer,
            $aq->numeric_answer_snapshot ?? $question?->numeric_answer,
        );

        return response()->json([
            'question_id' => (int) $aq->question_id,
            'is_correct' => $result['is_correct'],
            'correct_option_ids' => $correctIds,
            'correct_numeric_answer' => ($aq->numeric_answer_snapshot ?? $question?->numeric_answer) !== null
                ? (float) ($aq->numeric_answer_snapshot ?? $question->numeric_answer) : null,
            'explanation_en' => $question?->explanation_en,
            'explanation_bn' => $question?->explanation_bn,
        ]);
    }

    /** POST /exams/attempts/{id}/abandon */
    public function abandon(Request $request, int $id): JsonResponse
    {
        $attempt = $this->ownAttempt($request, $id);
        $attempt = $this->exams->abandon($attempt);

        return response()->json(['attempt' => $this->exams->serializeSummary($attempt)]);
    }

    /**
     * GET /exams/history — own attempts, running one first then graded
     * newest first. The in-progress attempt carries the live payload
     * (title, deadline/remaining, answered count) for Resume/End.
     */
    public function history(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        // An expired running attempt auto-grades so history never offers
        // Resume into a dead exam.
        ExamAttempt::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'in_progress')
            ->get()
            ->each(fn (ExamAttempt $a) => $this->exams->expireIfNeeded($a));

        $paginator = ExamAttempt::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['in_progress', 'graded'])
            ->when($request->query('mode'), fn ($q, $v) => $q->where('mode', $v))
            ->when($request->query('from'),
                fn ($q, $v) => $q->whereRaw('DATE(COALESCE(submitted_at, started_at)) >= ?', [$v]))
            ->when($request->query('to'),
                fn ($q, $v) => $q->whereRaw('DATE(COALESCE(submitted_at, started_at)) <= ?', [$v]))
            ->orderByRaw("CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END")
            ->orderByRaw('COALESCE(submitted_at, started_at) DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (ExamAttempt $attempt) => array_merge(
                    $this->exams->serializeSummary($attempt),
                    $attempt->status === 'in_progress'
                        ? $this->exams->serializeActiveAttempt($attempt) : [],
                ))
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** POST /exams/attempts/{id}/retry-incorrect */
    public function retryIncorrect(Request $request, int $id): JsonResponse
    {
        $source = $this->ownAttempt($request, $id);
        $attempt = $this->exams->retryIncorrect($request->user(), $source);

        return response()->json(['attempt' => $this->exams->serializeAttempt($attempt)], 201);
    }

    /**
     * GET /exams/available — active scheduled/model exams that have not
     * ended yet (upcoming ones included with is_open=false so the UI can
     * show the window). Starting is enforced server-side in ExamService.
     */
    public function available(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));
        $userId = (int) $request->user()->id;

        $paginator = Exam::query()
            ->where('status', 'active')
            ->whereIn('mode', ['scheduled', 'model_test'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderByRaw('starts_at IS NULL, starts_at ASC')
            ->orderBy('id')
            ->paginate($perPage);

        $exams = collect($paginator->items());
        $used = ExamAttempt::query()
            ->where('user_id', $userId)
            ->whereIn('exam_id', $exams->pluck('id')->all())
            ->selectRaw('exam_id, COUNT(*) as used')
            ->groupBy('exam_id')
            ->pluck('used', 'exam_id');

        return response()->json([
            'data' => $exams->map(function (Exam $exam) use ($used): array {
                $attemptsUsed = (int) ($used[$exam->id] ?? 0);
                $limit = (int) $exam->attempt_limit;

                return array_merge(ExamSerializer::make($exam), [
                    'attempts_used' => $attemptsUsed,
                    'attempts_remaining' => $limit > 0 ? max(0, $limit - $attemptsUsed) : null,
                ]);
            })->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * GET /exams/scheduled — scheduled/model exams for the viewer:
     * upcoming + open (like /available) PLUS finished ones they took
     * part in, so answers/result/rank stay reachable after the window.
     * Staff also see finished exams they did not take.
     */
    public function scheduledIndex(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));
        $user = $request->user();
        $staff = $user->isAdmin();

        $paginator = Exam::query()
            ->where('status', 'active')
            ->whereIn('mode', ['scheduled', 'model_test'])
            ->where(function ($q) use ($user, $staff): void {
                $q->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
                if ($staff) {
                    $q->orWhereNotNull('id');
                } else {
                    $q->orWhereIn('id', ExamAttempt::query()
                        ->where('user_id', $user->id)->whereNotNull('exam_id')
                        ->select('exam_id'));
                }
            })
            ->orderByRaw('ends_at IS NULL, ends_at DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (Exam $exam) => $this->exams->serializeScheduled($exam, $user))
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    private function scheduledExam(int $id): Exam
    {
        $exam = Exam::query()->find($id);
        if ($exam === null || $exam->status !== 'active'
            || ! in_array($exam->mode, ['scheduled', 'model_test'], true)) {
            throw new ApiException('exam_not_found', 404, 'Exam not found.', 'পরীক্ষাটি পাওয়া যায়নি।');
        }

        return $exam;
    }

    private function participated(Exam $exam, int $userId): bool
    {
        return ExamAttempt::query()
            ->where('exam_id', $exam->id)->where('user_id', $userId)->exists();
    }

    /**
     * GET /exams/scheduled/{id} — detail: window, own attempts, result
     * and rank (visible immediately), review release countdown. A
     * finished exam's detail is participant/staff only. No answers here.
     */
    public function scheduledShow(Request $request, int $id): JsonResponse
    {
        $exam = $this->scheduledExam($id);
        $user = $request->user();
        if (ExamService::windowFinished($exam)
            && ! $user->isAdmin()
            && ! $this->participated($exam, (int) $user->id)) {
            throw new ApiException(
                'review_participant_only', 403,
                'Only participants can view this finished exam.',
                'শুধু অংশগ্রহণকারীরা এই শেষ হওয়া পরীক্ষা দেখতে পারবে।',
            );
        }

        return response()->json(['exam' => $this->exams->serializeScheduled($exam, $user)]);
    }

    /**
     * GET /exams/scheduled/{id}/review — correct answers + explanations
     * + own choices. Release rule: participants only after the window
     * finishes (before that: 403 review_not_available with the release
     * time and NO answer keys anywhere); staff anytime (own attempt, a
     * chosen ?attempt_id=, or the fixed question set); non-participants
     * are blocked even after the window.
     */
    public function scheduledReview(Request $request, int $id): JsonResponse
    {
        $request->validate(['attempt_id' => ['nullable', 'integer', 'min:1']]);
        $exam = $this->scheduledExam($id);
        $user = $request->user();
        $staff = $user->isAdmin();
        $review = ExamService::reviewState($exam);

        if (! $staff) {
            if (! $this->participated($exam, (int) $user->id)) {
                throw new ApiException(
                    'review_participant_only', 403,
                    'Only participants can view the answers for this exam.',
                    'শুধু অংশগ্রহণকারীরা এই পরীক্ষার উত্তর দেখতে পারবে।',
                );
            }
            if (! $review['available']) {
                throw new ApiException(
                    'review_not_available', 403,
                    'Answers will be available after the exam window ends.',
                    'পরীক্ষার সময় শেষ হলে উত্তর দেখা যাবে।',
                    [
                        'review_available_at' => $review['available_at'],
                        'server_now' => now()->toIso8601String(),
                    ],
                );
            }
        }

        // Pick the attempt to review: staff may target any attempt of
        // this exam; otherwise the viewer's best graded attempt, else
        // their latest attempt (abandoned choices still show post-window).
        $attempt = null;
        if ($staff && $request->filled('attempt_id')) {
            $attempt = ExamAttempt::query()
                ->where('exam_id', $exam->id)
                ->find((int) $request->query('attempt_id'));
            if ($attempt === null) {
                throw new ApiException('attempt_not_found', 404, 'Attempt not found.', 'প্রচেষ্টাটি পাওয়া যায়নি।');
            }
        } else {
            $result = $this->exams->resultAndRank($exam, (int) $user->id);
            if ($result !== null) {
                $attempt = ExamAttempt::query()->find($result['attempt_id']);
            }
            $attempt ??= ExamAttempt::query()
                ->where('exam_id', $exam->id)->where('user_id', $user->id)
                ->orderByDesc('id')->first();
            if ($attempt !== null && $attempt->isExpired()) {
                $attempt = $this->exams->expireIfNeeded($attempt);
            }
        }

        $detail = $this->exams->serializeScheduled($exam, $user);
        if ($attempt !== null) {
            $serialized = $this->exams->serializeAttempt($attempt, forceReview: true);

            return response()->json([
                'exam' => $detail,
                'attempt' => $serialized,
                'questions' => $serialized['questions'],
                'result' => $detail['result'],
                'rank' => $detail['rank'],
                'review_available' => true,
                'review_available_at' => null,
            ]);
        }

        // Staff with no attempt of their own: the fixed question set
        // (pooled exams have per-attempt sets; pass ?attempt_id= there).
        $questions = $exam->questions()->with('options')->get()
            ->map(fn (Question $q): array => [
                'id' => (int) $q->id,
                'type' => $q->type,
                'difficulty' => $q->difficulty,
                'subject_id' => $q->subject_id !== null ? (int) $q->subject_id : null,
                'chapter_id' => $q->chapter_id !== null ? (int) $q->chapter_id : null,
                'body_en' => $q->body_en,
                'body_bn' => $q->body_bn,
                'marks' => (float) $q->marks,
                'negative_marks' => (float) $q->negative_marks,
                'options' => $q->options->map(fn (QuestionOption $o): array => [
                    'id' => (int) $o->id, 'body_en' => $o->body_en, 'body_bn' => $o->body_bn,
                    'is_correct' => (bool) $o->is_correct,
                ])->values()->all(),
                'selected_option_ids' => [],
                'selected_numeric_answer' => null,
                'correct_option_ids' => $q->options->where('is_correct', true)
                    ->pluck('id')->map(fn ($i) => (int) $i)->values()->all(),
                'correct_numeric_answer' => $q->numeric_answer !== null ? (float) $q->numeric_answer : null,
                'explanation_en' => $q->explanation_en,
                'explanation_bn' => $q->explanation_bn,
            ])->all();

        return response()->json([
            'exam' => $detail,
            'attempt' => null,
            'questions' => $questions,
            'result' => $detail['result'],
            'rank' => $detail['rank'],
            'review_available' => true,
            'review_available_at' => null,
        ]);
    }

    /**
     * GET /exams/{id}/leaderboard — best graded attempt per student.
     * Privacy: display name only (no email, no user id). 403 when the
     * exam has leaderboards disabled, 404 when missing/not active.
     */
    public function leaderboard(Request $request, int $id): JsonResponse
    {
        $exam = Exam::query()->find($id);
        if ($exam === null || $exam->status !== 'active') {
            throw new ApiException('exam_not_found', 404, 'Exam not found.', 'পরীক্ষাটি পাওয়া যায়নি।');
        }
        if (! app(\App\Services\SettingsService::class)->flagEnabled('leaderboard') || ! $exam->leaderboard_enabled) {
            throw new ApiException(
                'leaderboard_disabled', 403,
                'The leaderboard is not enabled for this exam.',
                'এই পরীক্ষার জন্য লিডারবোর্ড চালু নেই।',
            );
        }

        $perPage = max(1, min((int) $request->query('per_page', 20), 50));
        $page = max(1, (int) $request->query('page', 1));

        // Best graded attempt per student, ranked in SQL (window function,
        // MySQL 8+/MariaDB 10.2+/SQLite): highest score, then fastest,
        // then earliest. No PHP-side loading of every attempt.
        $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
        $duration = $driver === 'mysql'
            ? 'TIMESTAMPDIFF(SECOND, started_at, submitted_at)'
            : "(strftime('%s', submitted_at) - strftime('%s', started_at))";
        $ranked = \Illuminate\Support\Facades\DB::table('exam_attempts')
            ->where('exam_id', $exam->id)->where('status', 'graded')->whereNull('invalidated_at')
            ->selectRaw("exam_attempts.*, {$duration} as duration_seconds,
                ROW_NUMBER() OVER (PARTITION BY user_id
                    ORDER BY score DESC, {$duration} ASC, submitted_at ASC, id ASC) as rn");
        $bestQuery = \Illuminate\Support\Facades\DB::query()->fromSub($ranked, 'ranked')
            ->where('rn', 1)
            ->join('users', 'users.id', '=', 'ranked.user_id')
            ->select('ranked.*', 'users.name as display_name')
            ->orderByDesc('ranked.score')->orderBy('ranked.duration_seconds')
            ->orderBy('ranked.submitted_at')->orderBy('ranked.id');
        $total = (clone $bestQuery)->count();
        $rows = $bestQuery->forPage($page, $perPage)->get();
        $meId = (int) $request->user()->id;

        return response()->json([
            'exam' => ExamSerializer::make($exam),
            'data' => $rows->values()->map(fn ($a, int $i): array => [
                'rank' => ($page - 1) * $perPage + $i + 1,
                'display_name' => $a->display_name ?? 'Student',
                'is_me' => (int) $a->user_id === $meId,
                'score' => (float) ($a->score ?? 0),
                'max_score' => (float) ($a->max_score ?? 0),
                'correct_count' => (int) $a->correct_count,
                'wrong_count' => (int) $a->wrong_count,
                'skipped_count' => (int) $a->skipped_count,
                'time_seconds' => $a->duration_seconds !== null ? max(0, (int) $a->duration_seconds) : null,
                'submitted_at' => $a->submitted_at !== null ? date('c', strtotime((string) $a->submitted_at)) : null,
            ])->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }


    /** GET /favourites (?ids_only=1 = every favourited question id,
     *  for consistent favourite state in exam/result without the
     *  50-row page cap hiding older favourites) */
    public function favouritesIndex(Request $request): JsonResponse
    {
        if ($request->boolean('ids_only')) {
            $ids = Favourite::query()->where('user_id', $request->user()->id)
                ->orderByDesc('id')->limit(5000)->pluck('question_id')
                ->map(fn ($id) => (int) $id)->all();

            return response()->json(['data' => $ids, 'question_ids' => $ids]);
        }
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Favourite::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $favourites = collect($paginator->items());
        $questions = LearningController::entitledQuestions((int) $request->user()->id)
            ->whereIn('questions.id', $favourites->pluck('question_id')->all())
            ->get()
            ->keyBy('id');
        $options = QuestionOption::query()
            ->whereIn('question_id', $favourites->pluck('question_id')->all())
            ->orderBy('sort_order')
            ->get()
            ->groupBy('question_id');

        return response()->json([
            'data' => $favourites->map(function (Favourite $favourite) use ($questions, $options): array {
                $question = $questions->get($favourite->question_id);

                return [
                    'id' => (int) $favourite->id,
                    'question_id' => (int) $favourite->question_id,
                    'note' => $favourite->note,
                    'created_at' => $favourite->created_at?->toIso8601String(),
                    'question' => $question === null ? null : $this->serializeQuestionSafely(
                        $question,
                        $options->get($question->id, collect()),
                    ),
                ];
            })->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** POST /favourites — idempotent. */
    public function favouritesStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $question = LearningController::entitledQuestions((int) $request->user()->id)
            ->where('questions.id', $validated['question_id'])->first();
        if ($question === null) {
            throw new ApiException('question_not_found', 404, 'Question not found.', 'প্রশ্নটি পাওয়া যায়নি।');
        }

        $favourite = Favourite::query()->firstOrCreate(
            ['user_id' => $request->user()->id, 'question_id' => $question->id],
            ['note' => $validated['note'] ?? null],
        );
        if (array_key_exists('note', $validated) && ! $favourite->wasRecentlyCreated) {
            $favourite->forceFill(['note' => $validated['note']])->save();
        }

        return response()->json([
            'favourite' => [
                'id' => (int) $favourite->id,
                'question_id' => (int) $favourite->question_id,
                'note' => $favourite->note,
                'created_at' => $favourite->created_at?->toIso8601String(),
            ],
        ], $favourite->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /favourites/{question} — idempotent. */
    public function favouritesDestroy(Request $request, int $question): JsonResponse
    {
        Favourite::query()
            ->where('user_id', $request->user()->id)
            ->where('question_id', $question)
            ->delete();

        return response()->json(['status' => 'ok', 'deleted' => true, 'message_en' => 'Removed from favourites.', 'message_bn' => 'পছন্দের তালিকা থেকে সরানো হয়েছে।']);
    }

    /** POST /questions/{id}/report */
    public function reportQuestion(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        $question = LearningController::entitledQuestions((int) $request->user()->id)
            ->where('questions.id', $id)->first();
        if ($question === null) {
            throw new ApiException('question_not_found', 404, 'Question not found.', 'প্রশ্নটি পাওয়া যায়নি।');
        }

        $reason = trim($validated['reason']);
        if (! empty($validated['details'])) {
            $reason .= "\n\n".trim($validated['details']);
        }

        $report = QuestionReport::create([
            'user_id' => $request->user()->id,
            'question_id' => $question->id,
            'reason' => $reason,
            'status' => 'open',
        ]);

        return response()->json([
            'report' => [
                'id' => (int) $report->id,
                'question_id' => (int) $report->question_id,
                'status' => $report->status,
                'created_at' => $report->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    private function ownAttempt(Request $request, int $id): ExamAttempt
    {
        $attempt = ExamAttempt::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if ($attempt === null) {
            throw new ApiException('attempt_not_found', 404, 'Attempt not found.', 'প্রচেষ্টাটি পাওয়া যায়নি।');
        }

        return $attempt;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, QuestionOption>  $options
     * @return array<string, mixed>
     */
    private function serializeQuestionSafely(Question $question, $options): array
    {
        return [
            'id' => (int) $question->id,
            'type' => $question->type,
            'difficulty' => $question->difficulty,
            'subject_id' => $question->subject_id !== null ? (int) $question->subject_id : null,
            'chapter_id' => $question->chapter_id !== null ? (int) $question->chapter_id : null,
            'body_en' => $question->body_en,
            'body_bn' => $question->body_bn,
            'marks' => (float) $question->marks,
            'negative_marks' => (float) $question->negative_marks,
            'options' => $options->map(fn (QuestionOption $option): array => [
                'id' => (int) $option->id,
                'body_en' => $option->body_en,
                'body_bn' => $option->body_bn,
            ])->values()->all(),
        ];
    }
}
