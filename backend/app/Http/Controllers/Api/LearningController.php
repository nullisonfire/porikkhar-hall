<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ExamService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Student learning surfaces: dashboard aggregate, wrong-questions +
 * mastery, entitled question-bank browse (answers only via reveal), exam-setup
 * eligible count. Entitlement mirrors ExamService question selection:
 * free questions for everyone; subscription questions only when an
 * active subscription covers the question's level. Staff (admin/root)
 * are entitled to every scope so they can preview/test the platform
 * they operate without buying a plan first — without this, root saw
 * eligible_count 0 for its own published subscription questions.
 */
class LearningController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(private readonly ExamService $exams) {}

    /** Staff preview entitlement: admin/root see every access scope. */
    public static function isStaff(int $userId): bool
    {
        return User::query()->whereKey($userId)
            ->whereIn('role', ['admin', 'root'])->exists();
    }

    /**
     * Live questions under active taxonomy ancestry (subject, level,
     * track, chapter) — the exact ancestry gate ExamService applies,
     * so eligible-count and the exam pool can never disagree.
     */
    public static function liveQuestions(): Builder
    {
        return Question::query()
            ->whereIn('questions.status', Question::LIVE_STATUSES)
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->leftJoin('tracks', 'tracks.id', '=', 'levels.track_id')
            ->leftJoin('chapters', 'chapters.id', '=', 'questions.chapter_id')
            ->where('subjects.is_active', true)
            ->where('levels.is_active', true)
            ->where(fn ($q) => $q->whereNull('tracks.id')->orWhere('tracks.is_active', true))
            ->where(fn ($q) => $q->whereNull('questions.chapter_id')->orWhere('chapters.is_active', true))
            ->select('questions.*');
    }

    /** Entitled, active questions query for a user. */
    public static function entitledQuestions(int $userId): Builder
    {
        $levels = Subscription::query()->where('user_id', $userId)->active()->pluck('level_id');
        $hasAll = $levels->contains(null) || self::isStaff($userId);
        $covered = $levels->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->all();

        return self::liveQuestions()
            ->where(function ($q) use ($hasAll, $covered): void {
                $q->whereIn('questions.access_scope', ['free', 'public']);
                if ($hasAll) {
                    $q->orWhereIn('questions.access_scope', ['subscription', 'premium', 'paid']);
                } elseif ($covered !== []) {
                    $q->orWhere(fn ($sub) => $sub->whereIn('questions.access_scope', ['subscription', 'premium', 'paid'])
                        ->whereIn('subjects.level_id', $covered));
                }
            });
    }

    public static function isEntitled(int $userId, Question $question): bool
    {
        return self::entitledQuestions($userId)->where('questions.id', $question->id)->exists();
    }

    /**
     * Exclude attempts whose answers are not released yet: a graded
     * scheduled/model attempt inside its window must not surface through
     * wrong-questions/mastery/drill (correct options + explanations, or
     * a practice-check oracle) before the window ends. Expects a query
     * already joined to exam_attempts.
     */
    private static function releasedAttemptsOnly($query)
    {
        return $query
            ->leftJoin('exams as release_exams', 'release_exams.id', '=', 'exam_attempts.exam_id')
            ->where(fn ($q) => $q
                ->whereNull('release_exams.id')
                ->orWhereNotIn('release_exams.mode', ['scheduled', 'model_test'])
                ->orWhereNull('release_exams.ends_at')
                ->orWhere('release_exams.ends_at', '<=', now()));
    }

    // ---- Dashboard -------------------------------------------------------------

    /** GET /dashboard */
    /** @return list<int> question ids whose latest graded answer is wrong */
    public static function wrongQuestionIds(int $userId): array
    {
        $rows = self::releasedAttemptsOnly(DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id'))
            ->where('exam_attempts.user_id', $userId)
            ->where('exam_attempts.status', 'graded')
            ->whereNotNull('attempt_questions.is_correct')
            ->orderBy('exam_attempts.submitted_at')->orderBy('attempt_questions.id')
            ->get(['attempt_questions.question_id', 'attempt_questions.is_correct']);
        $latest = [];
        foreach ($rows as $r) { $latest[(int) $r->question_id] = (bool) $r->is_correct; }

        return array_keys(array_filter($latest, fn ($ok) => ! $ok));
    }

    /** @return list<int> ever-wrong but latest answer correct */
    public static function masteredQuestionIds(int $userId): array
    {
        $rows = self::releasedAttemptsOnly(DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id'))
            ->where('exam_attempts.user_id', $userId)
            ->where('exam_attempts.status', 'graded')
            ->whereNotNull('attempt_questions.is_correct')
            ->orderBy('exam_attempts.submitted_at')->orderBy('attempt_questions.id')
            ->get(['attempt_questions.question_id', 'attempt_questions.is_correct']);
        $latest = []; $everWrong = [];
        foreach ($rows as $r) {
            $latest[(int) $r->question_id] = (bool) $r->is_correct;
            if (! $r->is_correct) { $everWrong[(int) $r->question_id] = true; }
        }

        return array_values(array_filter(array_keys($everWrong), fn ($id) => ($latest[$id] ?? false) === true));
    }

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $uid = (int) $user->id;

        $totals = DB::table('exam_attempts')->where('user_id', $uid)
            ->selectRaw("COUNT(*) as total,
                SUM(CASE WHEN status='graded' THEN 1 ELSE 0 END) as graded,
                AVG(CASE WHEN status='graded' AND max_score>0 THEN score*100.0/max_score END) as avg_percent,
                SUM(CASE WHEN status='graded' THEN correct_count ELSE 0 END) as correct,
                SUM(CASE WHEN status='graded' THEN wrong_count ELSE 0 END) as wrong")
            ->first();

        $days = DB::table('exam_attempts')->where('user_id', $uid)->where('status', 'graded')
            ->selectRaw('DATE(submitted_at) as day')->groupByRaw('DATE(submitted_at)')
            ->orderByDesc('day')->limit(366)->pluck('day')->map(fn ($d) => (string) $d)->all();
        $streak = 0;
        $cursor = now()->startOfDay();
        if (! in_array($cursor->toDateString(), $days, true)) {
            $cursor->subDay();
        }
        while (in_array($cursor->toDateString(), $days, true)) {
            $streak++;
            $cursor->subDay();
        }

        $focusSubjects = DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
            ->join('questions', 'questions.id', '=', 'attempt_questions.question_id')
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->where('exam_attempts.user_id', $uid)->where('exam_attempts.status', 'graded')
            ->whereNotNull('attempt_questions.is_correct')
            ->groupBy('subjects.id', 'subjects.name_en', 'subjects.name_bn')
            ->selectRaw('subjects.id as subject_id, subjects.name_en, subjects.name_bn,
                COUNT(*) as answered, SUM(CASE WHEN attempt_questions.is_correct=1 THEN 1 ELSE 0 END) as correct')
            ->orderByRaw('CASE WHEN COUNT(*)=0 THEN 1 ELSE SUM(CASE WHEN attempt_questions.is_correct=1 THEN 1 ELSE 0 END)*1.0/COUNT(*) END ASC')
            ->limit(5)->get()
            ->map(fn ($r) => [
                'subject_id' => (int) $r->subject_id, 'name_en' => $r->name_en, 'name_bn' => $r->name_bn,
                'answered' => (int) $r->answered, 'correct' => (int) $r->correct,
                'accuracy_percent' => $r->answered > 0 ? round($r->correct * 100.0 / $r->answered, 2) : null,
            ])->all();

        $recent = ExamAttempt::query()->where('user_id', $uid)
            ->orderByDesc('started_at')->orderByDesc('id')->limit(5)->get()
            ->map(fn (ExamAttempt $a) => $this->exams->serializeSummary($a))->all();

        $subscription = $user->activeSubscriptionFor();
        // Same audience + dismissal rules as GET /announcements, so the
        // dashboard surface and the list never disagree (a modal/role/
        // level announcement must not vanish here or leak to others).
        $levelIds = Subscription::query()->where('user_id', $uid)->active()
            ->whereNotNull('level_id')->pluck('level_id')->all();
        $dismissed = DB::table('announcement_dismissals')->where('user_id', $uid)
            ->pluck('announcement_id');
        $announcement = Announcement::query()->published()
            ->whereNotIn('id', $dismissed)
            ->visibleTo($user, $levelIds, $subscription !== null)
            ->first();

        $correct = (int) ($totals->correct ?? 0);
        $wrong = (int) ($totals->wrong ?? 0);

        return response()->json(['dashboard' => [
            'stats' => [
                'total_attempts' => (int) ($totals->total ?? 0),
                'graded_attempts' => (int) ($totals->graded ?? 0),
                'avg_score_percent' => isset($totals->avg_percent) && $totals->avg_percent !== null
                    ? round((float) $totals->avg_percent, 2) : null,
                'accuracy_percent' => ($correct + $wrong) > 0 ? round($correct * 100.0 / ($correct + $wrong), 2) : null,
                'streak_days' => $streak,
                'wrong_questions_count' => $this->wrongQuestionIdCollection($uid)->count(),
                'favourites_count' => DB::table('favourites')->where('user_id', $uid)->count(),
                'unread_notifications' => DB::table('notifications')->where('user_id', $uid)->whereNull('read_at')->count(),
            ],
            'focus_subjects' => $focusSubjects,
            'recent_attempts' => $recent,
            'subscription' => $subscription === null ? null : [
                'id' => (int) $subscription->id,
                'plan_id' => $subscription->plan_id !== null ? (int) $subscription->plan_id : null,
                'level_id' => $subscription->level_id !== null ? (int) $subscription->level_id : null,
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'days_left' => max(0, (int) now()->diffInDays($subscription->expires_at, false)),
            ],
            'announcement' => $announcement === null ? null : [
                'id' => (int) $announcement->id, 'title_en' => $announcement->title_en,
                'title_bn' => $announcement->title_bn, 'body_en' => $announcement->body_en,
                'body_bn' => $announcement->body_bn,
                'display_type' => $announcement->display_type ?? 'banner',
                'type' => $announcement->display_type ?? 'banner',
                'is_important' => (bool) ($announcement->is_important ?? false),
            ],
        ]]);
    }

    // ---- Wrong questions / mastery ----------------------------------------------

    /**
     * Question ids whose LATEST graded answer is wrong (mastery model:
     * answering correctly later removes the question from the wrong set).
     */
    private function wrongQuestionIdCollection(int $userId)
    {
        $latest = self::releasedAttemptsOnly(DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id'))
            ->where('exam_attempts.user_id', $userId)
            ->where('exam_attempts.status', 'graded')
            ->whereNotNull('attempt_questions.is_correct')
            ->groupBy('attempt_questions.question_id')
            ->selectRaw('attempt_questions.question_id, MAX(attempt_questions.id) as latest_id');

        return DB::table('attempt_questions')
            ->joinSub($latest, 'latest', fn ($join) => $join->on('attempt_questions.id', '=', 'latest.latest_id'))
            ->where('attempt_questions.is_correct', false)
            ->pluck('attempt_questions.question_id');
    }

    /** GET /wrong-questions?subject_id=&chapter_id=&difficulty= */
    public function wrongQuestions(Request $request): JsonResponse
    {
        $request->validate([
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
        ]);
        $uid = (int) $request->user()->id;
        $wrongIds = $this->wrongQuestionIdCollection($uid);

        $query = Question::query()->with('options')->whereIn('id', $wrongIds)
            ->when($request->filled('subject_id'), fn ($q) => $q->where('subject_id', (int) $request->query('subject_id')))
            ->when($request->filled('chapter_id'), fn ($q) => $q->where('chapter_id', (int) $request->query('chapter_id')))
            ->when($request->filled('difficulty'), fn ($q) => $q->where('difficulty', $request->query('difficulty')))
            ->orderByDesc('id');
        $p = $query->paginate($this->perPage($request));

        // Review shape: the student already answered these in a graded
        // attempt, so correct options + explanation are safe to show.
        // Passage children carry parent_id + passage for grouping.
        $data = \App\Support\StudentQuestionSerializer::many(
            collect($p->items()), reveal: true);

        return response()->json([
            'data' => $data,
            'meta' => $this->meta($p),
            'mastery' => $this->masterySummary($uid),
        ]);
    }

    private function masterySummary(int $uid): array
    {
        $bySubject = DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
            ->join('questions', 'questions.id', '=', 'attempt_questions.question_id')
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->where('exam_attempts.user_id', $uid)->where('exam_attempts.status', 'graded')
            ->whereNotNull('attempt_questions.is_correct')
            ->groupBy('subjects.id', 'subjects.name_en', 'subjects.name_bn')
            ->selectRaw('subjects.id as subject_id, subjects.name_en, subjects.name_bn,
                COUNT(*) as answered, SUM(CASE WHEN attempt_questions.is_correct=1 THEN 1 ELSE 0 END) as correct')
            ->orderByDesc('answered')->limit(50)->get()
            ->map(fn ($r) => [
                'subject_id' => (int) $r->subject_id, 'name_en' => $r->name_en, 'name_bn' => $r->name_bn,
                'answered' => (int) $r->answered, 'correct' => (int) $r->correct,
                'accuracy_percent' => $r->answered > 0 ? round($r->correct * 100.0 / $r->answered, 2) : null,
            ])->all();

        $everWrong = DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
            ->where('exam_attempts.user_id', $uid)->where('exam_attempts.status', 'graded')
            ->where('attempt_questions.is_correct', false)
            ->distinct()->count('attempt_questions.question_id');
        $stillWrong = $this->wrongQuestionIdCollection($uid)->count();

        return [
            'wrong_count' => $stillWrong,
            'ever_wrong_count' => $everWrong,
            'mastered_count' => max(0, $everWrong - $stillWrong),
            'by_subject' => $bySubject,
        ];
    }

    /** POST /wrong-questions/drill {subject_id?, chapter_id?, count?} */
    public function wrongDrill(Request $request): JsonResponse
    {
        $v = $request->validate([
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1'],
            'count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);
        $uid = (int) $request->user()->id;
        // Entitlement re-checked: lapsed subscription questions drop out.
        $ids = self::entitledQuestions($uid)
            ->whereIn('questions.id', $this->wrongQuestionIdCollection($uid))
            ->when(isset($v['subject_id']), fn ($q) => $q->where('questions.subject_id', (int) $v['subject_id']))
            ->when(isset($v['chapter_id']), fn ($q) => $q->where('questions.chapter_id', (int) $v['chapter_id']))
            ->inRandomOrder()->limit((int) ($v['count'] ?? 20))
            ->pluck('questions.id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            throw new ApiException('no_wrong_questions', 422, 'You have no wrong questions to drill.', 'অনুশীলনের মতো ভুল প্রশ্ন নেই।');
        }
        $attempt = $this->exams->startFromQuestions($request->user(), $ids, 'practice', $v['duration_minutes'] ?? null, ['source' => 'wrong_questions']);

        return response()->json(['attempt' => $this->exams->serializeAttempt($attempt)], 201);
    }

    // ---- Question bank browse -----------------------------------------------------

    /** GET /question-bank — entitled only, never answers/explanations. */
    public function questionBank(Request $request): JsonResponse
    {
        $request->validate([
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1'],
            'level_id' => ['nullable', 'integer', 'min:1'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'type' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        // Top-level rows only: a passage arrives once with its
        // children nested under questions[]/children[].
        $query = self::entitledQuestions((int) $request->user()->id)
            ->whereNull('questions.parent_id')
            ->when($request->filled('subject_id'), fn ($q) => $q->where('questions.subject_id', (int) $request->query('subject_id')))
            ->when($request->filled('chapter_id'), fn ($q) => $q->where('questions.chapter_id', (int) $request->query('chapter_id')))
            ->when($request->filled('level_id'), fn ($q) => $q->where('subjects.level_id', (int) $request->query('level_id')))
            ->when($request->filled('difficulty'), fn ($q) => $q->where('questions.difficulty', $request->query('difficulty')))
            ->when($request->filled('type'), function ($q) use ($request) {
                // A child-type filter also matches passages containing
                // such a child; type=passage matches groups only.
                $type = Question::normalizeType((string) $request->query('type'));
                $q->where(fn ($w) => $w->where('questions.type', $type)
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                        ->from('questions as bank_children')
                        ->whereColumn('bank_children.parent_id', 'questions.id')
                        ->where('bank_children.type', $type)));
            })
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw("questions.body_en LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("questions.body_bn LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("questions.passage_en LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("questions.passage_bn LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                    ->from('questions as search_children')
                    ->whereColumn('search_children.parent_id', 'questions.id')
                    ->where(fn ($c) => $c
                        ->whereRaw("search_children.body_en LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                        ->orWhereRaw("search_children.body_bn LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])))))
            ->orderBy('questions.id');
        $p = $query->paginate($this->perPage($request));

        return response()->json([
            'data' => \App\Support\StudentQuestionSerializer::many(collect($p->items())),
            'meta' => $this->meta($p),
        ]);
    }

    /** GET /question-bank/{id} — 404 when not entitled (no existence leak). */
    public function questionBankShow(Request $request, int $id): JsonResponse
    {
        $question = self::entitledQuestions((int) $request->user()->id)
            ->where('questions.id', $id)->first();
        if ($question === null) {
            $this->notFound('Question not found.', 'প্রশ্নটি পাওয়া যায়নি।');
        }
        return response()->json([
            'question' => \App\Support\StudentQuestionSerializer::many(collect([$question]))[0],
        ]);
    }

    /**
     * POST /question-bank/reveal {ids:[...]} — correct answers +
     * explanations, only for entitled questions, fetched on demand so
     * list payloads never carry answers. Questions inside the user's
     * running attempt or an unreleased scheduled/model window are
     * omitted (no answer oracle mid-exam).
     */
    public function questionBankReveal(Request $request): JsonResponse
    {
        $v = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        $uid = (int) $request->user()->id;
        $ids = array_values(array_unique(array_map('intval', $v['ids'])));
        // A passage parent id reveals its children (each entry carries
        // parent_id + passage); gating below applies per child.
        $childIds = Question::query()->whereIn('parent_id', $ids)->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique(array_merge($ids, $childIds)));
        $blocked = DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
            ->leftJoin('exams', 'exams.id', '=', 'exam_attempts.exam_id')
            ->where('exam_attempts.user_id', $uid)
            ->whereIn('attempt_questions.question_id', $ids)
            ->where(fn ($q) => $q
                ->where('exam_attempts.status', 'in_progress')
                ->orWhere(fn ($w) => $w
                    ->whereIn('exams.mode', ['scheduled', 'model_test'])
                    ->whereNotNull('exams.ends_at')
                    ->where('exams.ends_at', '>', now())))
            ->distinct()->pluck('attempt_questions.question_id')
            ->map(fn ($id) => (int) $id)->all();
        $questions = self::entitledQuestions($uid)
            ->whereIn('questions.id', $ids)
            ->where('questions.type', '!=', 'passage')
            ->when($blocked !== [], fn ($q) => $q->whereNotIn('questions.id', $blocked))
            ->get();
        $options = DB::table('question_options')
            ->whereIn('question_id', $questions->pluck('id')->all())
            ->where('is_correct', true)->get()->groupBy('question_id');
        $parents = Question::query()
            ->whereIn('id', $questions->pluck('parent_id')->filter()->unique()->all())
            ->get()->keyBy('id');

        return response()->json([
            'data' => $questions->map(fn (Question $q) => [
                'id' => (int) $q->id,
                'parent_id' => $q->parent_id !== null ? (int) $q->parent_id : null,
                'type' => Question::normalizeType($q->type),
                'passage' => \App\Support\StudentQuestionSerializer::passagePayload(
                    $q->parent_id !== null ? $parents->get($q->parent_id) : null),
                'correct_option_ids' => collect($options->get($q->id, collect()))
                    ->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'correct_numeric_answer' => $q->numeric_answer !== null
                    ? (float) $q->numeric_answer : null,
                'numeric_tolerance' => $q->numeric_tolerance !== null
                    ? (float) $q->numeric_tolerance : null,
                'numeric_unit' => $q->numeric_unit,
                'explanation_en' => $q->explanation_en,
                'explanation_bn' => $q->explanation_bn,
            ])->all(),
        ]);
    }

    // ---- Exam setup eligible count ---------------------------------------------------

    /** GET /exams/eligible-count?level_id&subject_id&chapter_ids[]&difficulty&exclude_mastered */
    public function eligibleCount(Request $request): JsonResponse
    {
        $request->validate([
            'level_id' => ['nullable', 'integer', 'min:1'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1'],
            'chapter_ids' => ['nullable', 'array', 'max:100'],
            'chapter_ids.*' => ['integer', 'min:1'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'exclude_mastered' => ['nullable', 'boolean'],
            'only_wrong' => ['nullable', 'boolean'],
            'only_favourites' => ['nullable', 'boolean'],
        ]);
        $uid = (int) $request->user()->id;
        $applyFilters = function (Builder $query) use ($request, $uid): Builder {
            // Eligible/locked counts count answerable questions:
            // passage children count, the parent group row does not.
            $query->where('questions.type', '!=', 'passage');
            $query
                ->when($request->filled('level_id'), fn ($q) => $q->where('subjects.level_id', (int) $request->query('level_id')))
                ->when($request->filled('subject_id'), fn ($q) => $q->where('questions.subject_id', (int) $request->query('subject_id')))
                ->when($request->filled('chapter_id'), fn ($q) => $q->where('questions.chapter_id', (int) $request->query('chapter_id')))
                ->when($request->filled('chapter_ids'), fn ($q) => $q->whereIn('questions.chapter_id', array_map('intval', (array) $request->query('chapter_ids'))))
                ->when($request->filled('difficulty'), fn ($q) => $q->where('questions.difficulty', $request->query('difficulty')));

            if ($request->boolean('only_wrong')) {
                $query->whereIn('questions.id', $this->wrongQuestionIdCollection($uid));
            }
            if ($request->boolean('only_favourites')) {
                $favouriteIds = DB::table('favourites')->where('user_id', $uid)
                    ->pluck('question_id')->map(fn ($id) => (int) $id)->all();
                $query->where(fn ($q) => $q
                    ->whereIn('questions.id', $favouriteIds === [] ? [0] : $favouriteIds)
                    ->orWhereIn('questions.parent_id', $favouriteIds === [] ? [0] : $favouriteIds));
            }
            if ($request->boolean('exclude_mastered')) {
                $mastered = DB::table('attempt_questions')
                    ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
                    ->where('exam_attempts.user_id', $uid)->where('exam_attempts.status', 'graded')
                    ->where('attempt_questions.is_correct', true)
                    ->distinct()->pluck('attempt_questions.question_id');
                $query->whereNotIn('questions.id', $mastered);
            }

            return $query;
        };

        $eligible = $applyFilters(self::entitledQuestions($uid))->count();

        // Locked = live questions matching the same filters that this
        // user cannot take yet (subscription scope, no covering plan).
        // Reported separately so setup never shows a silent zero when
        // content exists behind a plan. Staff are never locked.
        $locked = 0;
        if (! self::isStaff($uid)) {
            $levels = Subscription::query()->where('user_id', $uid)->active()->pluck('level_id');
            if (! $levels->contains(null)) {
                $covered = $levels->filter(fn ($id) => $id !== null)
                    ->map(fn ($id) => (int) $id)->all();
                $locked = $applyFilters(self::liveQuestions())
                    ->whereIn('questions.access_scope', ['subscription', 'premium', 'paid'])
                    ->when($covered !== [], fn ($q) => $q->whereNotIn('subjects.level_id', $covered))
                    ->count();
            }
        }

        return response()->json([
            'eligible_count' => $eligible,
            'locked_count' => $locked,
        ]);
    }
}
