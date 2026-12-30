<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AttemptQuestion;
use App\Models\Chapter;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exam attempt lifecycle: start (server-side question selection with
 * entitlement checks), autosave, submit/grade, abandon, retry-incorrect.
 *
 * Invariants:
 *  - One in-progress attempt per user. An expired one is auto-graded
 *    before a new attempt may start; a live one yields
 *    409 active_attempt_exists with its id.
 *  - Question selection is server-side and random; subscription-scope
 *    questions are only included when an active subscription covers the
 *    question's level (level_id null covers all levels).
 *  - Option order is shuffled per attempt and snapshotted in
 *    attempt_questions.option_order.
 *  - Safe serialization never contains is_correct, explanations, or the
 *    correct numeric answer before grading.
 */
class ExamService
{
    public function __construct(
        private readonly ScoringService $scoring,
        private readonly ?SettingsService $settings = null,
    ) {}

    private function settings(): SettingsService
    {
        return $this->settings ?? app(SettingsService::class);
    }

    /**
     * S-11 entitled-harvesting mitigation. An entitled student can
     * legitimately see questions (practice reveal is a feature), so
     * this cannot eliminate harvesting — it bounds its rate and makes
     * it visible: sustained practice/adhoc attempt creation is capped
     * per user (40/hour, 150/day, 8000 distinct questions exposed per
     * day, DB-counted so cache flushes do not reset it), and crossing
     * half those rates records a deduped security-event anomaly for
     * admin review. Residual: slow harvesting within caps, and
     * multi-account harvesting, remain possible (SECURITY_LOOP3.md).
     */
    private function assertAttemptRate(User $user): void
    {
        $reason = DB::transaction(function () use ($user): ?string {
            User::query()->lockForUpdate()->find($user->id);
            $practice = fn () => ExamAttempt::query()->where('user_id', $user->id)
                ->whereNotIn('mode', ['scheduled', 'model_test']);
            $hourAttempts = $practice()->where('created_at', '>=', now()->subHour())->count();
            $dayAttempts = $practice()->where('created_at', '>=', now()->subDay())->count();
            $dayExposure = (int) DB::table('attempt_questions')
                ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
                ->where('exam_attempts.user_id', $user->id)
                ->whereNotIn('exam_attempts.mode', ['scheduled', 'model_test'])
                ->where('exam_attempts.created_at', '>=', now()->subDay())
                ->distinct()->count('attempt_questions.question_id');
            $meta = ['attempts_last_hour' => $hourAttempts, 'attempts_last_day' => $dayAttempts,
                'distinct_questions_last_day' => $dayExposure];

            $blocked = $hourAttempts >= 40 ? 'attempts_per_hour'
                : ($dayAttempts >= 150 ? 'attempts_per_day'
                : ($dayExposure >= 8000 ? 'question_exposure_per_day' : null));
            if ($blocked !== null) {
                $this->recordAttemptAnomaly($user, 'attempt_rate_limited', 'warning',
                    array_merge($meta, ['limit' => $blocked]), 10);

                return $blocked;
            }
            if ($hourAttempts >= 20 || $dayExposure >= 4000) {
                $this->recordAttemptAnomaly($user, 'attempt_harvesting_anomaly', 'warning', $meta, 60);
            }

            return null;
        });
        if ($reason !== null) {
            throw new ApiException('attempt_rate_limited', 429,
                'You are starting attempts too quickly. Please wait a while and try again.',
                'আপনি খুব দ্রুত পরীক্ষা শুরু করছেন। কিছুক্ষণ অপেক্ষা করে আবার চেষ্টা করুন।',
                ['limit' => $reason]);
        }
    }

    /** Deduped security event (one per type per window per user). */
    private function recordAttemptAnomaly(User $user, string $type, string $severity, array $meta, int $dedupeMinutes): void
    {
        $recent = DB::table('security_events')->where('user_id', $user->id)
            ->where('type', $type)->where('created_at', '>=', now()->subMinutes($dedupeMinutes))->exists();
        if (! $recent) {
            \App\Support\SecurityRecorder::event(request(), $type, $severity, (int) $user->id, $meta);
        }
    }

    /**
     * Start an attempt.
     *
     * @param  array{mode?: string, exam_id?: int|null, level_id?: int|null, subject_id?: int|null, chapter_id?: int|null, difficulty?: string|null, question_count?: int, duration_minutes?: int|null}  $config
     */
    public function startAttempt(User $user, array $config): ExamAttempt
    {
        // S-11 harvesting throttle: practice/adhoc starts are capped
        // per user (see assertAttemptRate). Scheduled/model exams are
        // exempt — attempt_limit + window already bound them, and a
        // student must never be locked out of a live exam by practice.
        $examMode = ! empty($config['exam_id'])
            ? Exam::query()->whereKey((int) $config['exam_id'])->value('mode') : null;
        if (! in_array($examMode, ['scheduled', 'model_test'], true)) {
            $this->assertAttemptRate($user);
        }

        return DB::transaction(function () use ($user, $config): ExamAttempt {
            $this->lockUserAndClearExpired((int) $user->id);

            $exam = null;
            $mode = $config['mode'] ?? 'practice';
            if (empty($config['exam_id']) && $mode === 'practice'
                && ! $this->settings()->flagEnabled('practice_mode')) {
                throw new ApiException('feature_disabled', 403, 'Practice mode is currently unavailable.', 'অনুশীলন মোড এখন উপলব্ধ নয়।', ['feature' => 'practice_mode']);
            }
            $questionCount = (int) ($config['question_count']
                ?? $this->settings()->int('exam.default_question_count', 10));
            $defaultDuration = $this->settings()->int('exam.default_duration_minutes', 0);
            $duration = isset($config['duration_minutes']) && $config['duration_minutes'] !== null
                ? (int) $config['duration_minutes']
                : ($defaultDuration > 0 ? $defaultDuration : null);
            $levelId = isset($config['level_id']) ? (int) $config['level_id'] : null;
            $negativeMarking = array_key_exists('negative_marking', $config)
                ? (bool) $config['negative_marking'] : true;

            if (! empty($config['exam_id'])) {
                $exam = Exam::query()->find((int) $config['exam_id']);
                if ($exam === null || $exam->status !== 'active') {
                    throw new ApiException('exam_not_found', 404, 'Exam not found.', 'পরীক্ষাটি পাওয়া যায়নি।');
                }

                if (in_array($exam->mode, ['scheduled', 'model_test'], true)) {
                    if ($exam->starts_at !== null && now()->lessThan($exam->starts_at)) {
                        throw new ApiException(
                            'exam_not_started',
                            422,
                            'This exam has not started yet.',
                            'এই পরীক্ষা এখনো শুরু হয়নি।',
                            ['starts_at' => $exam->starts_at->toIso8601String()],
                        );
                    }
                    if ($exam->ends_at !== null && now()->greaterThan($exam->ends_at)) {
                        throw new ApiException(
                            'exam_ended',
                            422,
                            'This exam has ended.',
                            'এই পরীক্ষা শেষ হয়ে গেছে।',
                            ['ends_at' => $exam->ends_at->toIso8601String()],
                        );
                    }
                }

                $attemptLimit = (int) ($exam->attempt_limit ?? 0);
                if ($attemptLimit > 0) {
                    // Abandoned starts count for scheduled/model exams:
                    // no unlimited preview harvesting (S-09).
                    $used = ExamAttempt::query()
                        ->where('user_id', $user->id)
                        ->where('exam_id', $exam->id)
                        ->when(! in_array($exam->mode, ['scheduled', 'model_test'], true),
                            fn ($q) => $q->where('status', '!=', 'abandoned'))
                        ->count();
                    if ($used >= $attemptLimit) {
                        throw new ApiException(
                            'attempt_limit_reached',
                            422,
                            'You have used all attempts for this exam.',
                            'এই পরীক্ষার সব প্রচেষ্টা শেষ হয়ে গেছে।',
                            ['attempt_limit' => $attemptLimit],
                        );
                    }
                }

                // Exam-defined shape wins over client input, and client
                // selection filters can never steer the pool (S-10).
                $mode = $exam->mode;
                $questionCount = (int) $exam->question_count;
                $duration = (int) $exam->duration_minutes;
                $levelId = $exam->level_id !== null ? (int) $exam->level_id : null;
                $negativeMarking = (bool) $exam->negative_marking;
                $config = array_merge($config, [
                    'subject_id' => null, 'chapter_id' => null, 'chapter_ids' => null,
                    'difficulty' => null, 'exclude_mastered' => false,
                    'only_wrong' => false, 'only_favourites' => false,
                    // Whitelist, not denylist (V-3): exam attempts are
                    // ALWAYS server-shuffled with a per-attempt seed,
                    // whatever the client sends (randomize=false made
                    // the scheduled paper deterministic).
                    'randomize' => true,
                    'seed' => bin2hex(random_bytes(16)),
                ]);
            }

            $maxQuestions = max(1, min(200, $this->settings()->int('exam.max_question_count', 200)));
            $questionCount = max(1, min($questionCount, $maxQuestions));
            $duration ??= max(1, $questionCount); // default: ~1 minute per question
            $duration = max(1, min($duration, 600));

            $selected = $this->selectQuestions($user, $config, $levelId, $exam, $questionCount);
            // Passage parents expand to their answerable children;
            // question_count counts children, not groups.
            $questions = $this->expandQuestions($selected);
            if ($questions->isEmpty()) {
                throw new ApiException(
                    'no_questions_available',
                    422,
                    'No questions are available for this selection.',
                    'এই নির্বাচনের জন্য কোনো প্রশ্ন পাওয়া যায়নি।',
                );
            }
            if ($exam !== null) {
                // Fixed-set exams require the whole expanded set;
                // pooled exams require question_count answerable
                // questions. Never rank a partial attempt (S-34).
                $required = $this->fixedSetSize($exam) ?? $questionCount;
                if ($questions->count() < $required) {
                    throw new ApiException(
                        'subscription_required',
                        403,
                        'A subscription is required for the full question set of this exam.',
                        'এই পরীক্ষার পূর্ণ প্রশ্নের জন্য সাবস্ক্রিপশন প্রয়োজন।',
                        ['available' => $questions->count(), 'required' => $required],
                    );
                }
            }

            return $this->createAttempt($user, $questions, $mode, $duration, $exam?->id, [
                'requested' => [
                    'mode' => $config['mode'] ?? null,
                    'exam_id' => $config['exam_id'] ?? null,
                    'level_id' => $config['level_id'] ?? null,
                    'subject_id' => $config['subject_id'] ?? null,
                    'chapter_id' => $config['chapter_id'] ?? null,
                    'difficulty' => $config['difficulty'] ?? null,
                    'question_count' => $config['question_count'] ?? null,
                    'duration_minutes' => $config['duration_minutes'] ?? null,
                ],
                'question_count_requested' => $questionCount,
                'question_count_actual' => $questions->count(),
                'duration_minutes' => $duration,
                'question_ids' => $questions->pluck('id')->all(),
                'seed_hash' => isset($config['seed']) ? hash('sha256', (string) $config['seed']) : null,
            ], $negativeMarking, $exam?->ends_at);
        });
    }

    /**
     * Start a practice attempt from an explicit entitled question set
     * (wrong-question drill). Caller must entitlement-filter the ids.
     *
     * @param  list<int>  $questionIds
     */
    public function startFromQuestions(User $user, array $questionIds, string $mode = 'practice', ?int $durationMinutes = null, array $snapshot = []): ExamAttempt
    {
        $this->assertAttemptRate($user);

        return DB::transaction(function () use ($user, $questionIds, $mode, $durationMinutes, $snapshot): ExamAttempt {
            $this->lockUserAndClearExpired((int) $user->id);
            $questions = $this->expandQuestions(Question::query()->whereIn('id', $questionIds)
                ->whereIn('status', Question::LIVE_STATUSES)->get()
                ->sortBy(fn (Question $q) => array_search($q->id, $questionIds, true))->values());
            if ($questions->isEmpty()) {
                throw new ApiException('no_questions_available', 422, 'No questions are available for this selection.', 'এই নির্বাচনের জন্য কোনো প্রশ্ন পাওয়া যায়নি।');
            }
            $duration = $durationMinutes ?? max(1, $questions->count());

            return $this->createAttempt($user, $questions, $mode, max(1, min($duration, 600)), null, array_merge($snapshot, [
                'question_count_actual' => $questions->count(),
                'duration_minutes' => $duration,
                'question_ids' => $questions->pluck('id')->all(),
            ]));
        });
    }

    /**
     * New practice attempt containing only the questions answered wrong
     * (or skipped? no — wrong only) in a graded attempt.
     */
    public function retryIncorrect(User $user, ExamAttempt $source): ExamAttempt
    {
        $this->assertAttemptRate($user);

        return DB::transaction(function () use ($user, $source): ExamAttempt {
            $this->lockUserAndClearExpired((int) $user->id);

            if ($source->status !== 'graded') {
                throw new ApiException(
                    'attempt_not_graded',
                    422,
                    'Only a graded attempt can be retried.',
                    'শুধু মূল্যায়ন করা প্রচেষ্টা আবার দেওয়া যাবে।',
                );
            }

            $wrongIds = AttemptQuestion::query()
                ->where('attempt_id', $source->id)
                ->where('is_correct', false)
                ->orderBy('position')
                ->pluck('question_id')
                ->all();

            if ($source->exam_id !== null) {
                $sourceExam = Exam::query()->find($source->exam_id);
                if ($sourceExam !== null && in_array($sourceExam->mode, ['scheduled', 'model_test'], true)
                    && $sourceExam->ends_at !== null && now()->lessThan($sourceExam->ends_at)) {
                    throw new ApiException('review_not_available', 422, 'Retry is available after the exam window ends.', 'পরীক্ষার সময় শেষ হলে আবার চেষ্টা করা যাবে।');
                }
            }
            // Entitlement re-checked: lapsed subscriptions lose paid
            // questions from retry drills too (S-33).
            $questions = $this->expandQuestions(
                \App\Http\Controllers\Api\LearningController::entitledQuestions((int) $user->id)
                    ->whereIn('questions.id', $wrongIds)
                    ->get()
                    ->sortBy(fn (Question $q) => array_search($q->id, $wrongIds, true))
                    ->values());

            if ($questions->isEmpty()) {
                throw new ApiException(
                    'no_incorrect_questions',
                    422,
                    'There are no incorrect questions to retry.',
                    'আবার দেওয়ার মতো ভুল প্রশ্ন নেই।',
                );
            }

            $duration = max(1, $questions->count());

            return $this->createAttempt($user, $questions, 'practice', $duration, null, [
                'retry_of_attempt_id' => $source->id,
                'question_count_actual' => $questions->count(),
                'duration_minutes' => $duration,
                'question_ids' => $questions->pluck('id')->all(),
            ]);
        });
    }

    /**
     * Save answers. Rejects after the deadline (auto-grading first).
     *
     * @param  list<array{question_id: int, selected_option_ids?: list<int>|null, numeric_answer?: float|int|string|null, flagged?: bool|null}>  $answers
     */
    public function autosave(ExamAttempt $attempt, array $answers, ?int $currentIndex = null): ExamAttempt
    {
        // Grade outside the autosave transaction so the expiry grading
        // persists even though we then throw.
        if ($attempt->isExpired()) {
            $this->scoring->grade($attempt);
            throw new ApiException(
                'attempt_expired',
                422,
                'Time is up. Your attempt was submitted automatically.',
                'সময় শেষ। আপনার প্রচেষ্টা স্বয়ংক্রিয়ভাবে জমা দেওয়া হয়েছে।',
                ['attempt_id' => $attempt->id],
            );
        }

        return DB::transaction(function () use ($attempt, $answers, $currentIndex): ExamAttempt {
            /** @var ExamAttempt $locked */
            $locked = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            $this->assertInProgress($locked);

            if ($locked->deadline_at !== null && now()->greaterThan($locked->deadline_at)) {
                // Raced past the deadline between check and lock: grade in
                // this transaction, then report expiry via a marker the
                // caller converts — simplest correct path is to grade and
                // throw after commit, handled by the pre-check above in
                // practice. Here we grade and return the graded attempt.
                $this->scoring->grade($locked);

                return $locked->refresh();
            }

            $attemptQuestions = AttemptQuestion::query()
                ->where('attempt_id', $locked->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('question_id');

            $questionIds = $attemptQuestions->keys()->all();
            $questions = Question::query()->whereIn('id', $questionIds)->get()->keyBy('id');
            $optionIdsByQuestion = QuestionOption::query()
                ->whereIn('question_id', $questionIds)
                ->get()
                ->groupBy('question_id')
                ->map(fn ($options) => $options->pluck('id')->map(fn ($id) => (int) $id)->all());

            foreach ($answers as $index => $answer) {
                $questionId = (int) ($answer['question_id'] ?? 0);
                $attemptQuestion = $attemptQuestions->get($questionId);
                if ($attemptQuestion === null) {
                    throw ValidationException::withMessages([
                        "answers.{$index}.question_id" => 'This question is not part of the attempt.',
                    ]);
                }

                $question = $questions->get($questionId);
                $updates = [];

                if (array_key_exists('selected_option_ids', $answer) && $answer['selected_option_ids'] !== null) {
                    $selected = array_values(array_unique(array_map('intval', (array) $answer['selected_option_ids'])));
                    $validIds = $optionIdsByQuestion->get($questionId, []);
                    if (array_diff($selected, $validIds) !== []) {
                        throw ValidationException::withMessages([
                            "answers.{$index}.selected_option_ids" => 'Selected options do not belong to this question.',
                        ]);
                    }
                    if ($question !== null
                        && in_array(Question::normalizeType($question->type), ['single_choice', 'true_false'], true)
                        && count($selected) > 1) {
                        throw ValidationException::withMessages([
                            "answers.{$index}.selected_option_ids" => 'Only one option can be selected for this question.',
                        ]);
                    }
                    $updates['selected_option_ids'] = $selected;
                }

                if (array_key_exists('numeric_answer', $answer)) {
                    $updates['numeric_answer'] = $answer['numeric_answer'] === null || $answer['numeric_answer'] === ''
                        ? null
                        : (float) $answer['numeric_answer'];
                }

                if (array_key_exists('flagged', $answer) && $answer['flagged'] !== null) {
                    $updates['flagged'] = (bool) $answer['flagged'];
                }

                $hasAnswer = ! empty($updates['selected_option_ids'] ?? null)
                    || ($updates['numeric_answer'] ?? null) !== null;
                if ($hasAnswer) {
                    $updates['answered_at'] = now();
                }

                if ($updates !== []) {
                    $attemptQuestion->forceFill($updates)->save();
                }
            }

            if ($currentIndex !== null) {
                $maxIndex = max(0, $attemptQuestions->count() - 1);
                $locked->forceFill(['current_index' => max(0, min($currentIndex, $maxIndex))])->save();
            }

            return $locked->refresh();
        });
    }

    /**
     * Submit and grade. Idempotent: resubmitting a graded attempt (with
     * any key) returns the same result. Submitting after the deadline
     * still grades whatever was autosaved.
     */
    public function submit(ExamAttempt $attempt, ?string $idempotencyKey = null): ExamAttempt
    {
        return DB::transaction(function () use ($attempt, $idempotencyKey): ExamAttempt {
            /** @var ExamAttempt $locked */
            $locked = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($locked->status === 'graded') {
                return $locked;
            }
            if ($locked->status === 'abandoned') {
                throw new ApiException(
                    'attempt_abandoned',
                    422,
                    'This attempt was abandoned.',
                    'এই প্রচেষ্টা বাতিল করা হয়েছে।',
                );
            }

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                // Per-user scope; a key never returns a different attempt (S-37).
                $other = ExamAttempt::query()
                    ->where('user_id', $locked->user_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->where('id', '!=', $locked->id)
                    ->first();
                if ($other !== null) {
                    throw new ApiException(
                        'idempotency_conflict',
                        409,
                        'This idempotency key was already used for another attempt.',
                        'এই আইডেমপোটেন্সি কী অন্য প্রচেষ্টায় ব্যবহার করা হয়েছে।',
                    );
                }
                $locked->forceFill(['idempotency_key' => $idempotencyKey]);
            }

            $locked->forceFill([
                'status' => 'submitted',
                'submitted_at' => $locked->submitted_at ?? now(),
            ])->save();

            $this->scoring->grade($locked);

            return $locked->refresh();
        });
    }

    public function abandon(ExamAttempt $attempt): ExamAttempt
    {
        return DB::transaction(function () use ($attempt): ExamAttempt {
            /** @var ExamAttempt $locked */
            $locked = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($locked->status === 'abandoned') {
                return $locked;
            }
            if ($locked->status !== 'in_progress') {
                throw new ApiException(
                    'attempt_not_in_progress',
                    422,
                    'Only an in-progress attempt can be abandoned.',
                    'শুধু চলমান প্রচেষ্টা বাতিল করা যাবে।',
                );
            }

            $locked->forceFill(['status' => 'abandoned'])->save();

            return $locked;
        });
    }

    /** Auto-grade an in-progress attempt whose deadline has passed. */
    public function expireIfNeeded(ExamAttempt $attempt): ExamAttempt
    {
        if ($attempt->isExpired()) {
            $this->scoring->grade($attempt);
            $attempt->refresh();
        }

        return $attempt;
    }

    /**
     * Safe attempt serialization. Review fields (correct options,
     * explanations, correct numeric answer, per-question result) are only
     * included once the attempt is graded.
     *
     * @return array<string, mixed>
     */
    public function serializeAttempt(ExamAttempt $attempt, bool $forceReview = false): array
    {
        $graded = $attempt->status === 'graded';
        // Scheduled/model review (correct answers, explanations) is withheld
        // until the exam window ends, closing the answer oracle (S-11).
        // $forceReview is only for callers that already authorized review
        // (staff anytime, or a participant after the window ended —
        // including an abandoned attempt, whose choices still show).
        $reviewAvailable = $graded || $forceReview;
        $reviewAvailableAt = null;
        if (! $forceReview && $graded && $attempt->exam_id !== null) {
            $exam = Exam::query()->find($attempt->exam_id);
            if ($exam !== null && in_array($exam->mode, ['scheduled', 'model_test'], true)
                && $exam->ends_at !== null && now()->lessThan($exam->ends_at)) {
                $reviewAvailable = false;
                $reviewAvailableAt = $exam->ends_at->toIso8601String();
            }
        }
        $graded = $reviewAvailable;

        $attemptQuestions = AttemptQuestion::query()
            ->where('attempt_id', $attempt->id)
            ->orderBy('position')
            ->get();
        $questionIds = $attemptQuestions->pluck('question_id')->all();
        $questions = Question::query()->whereIn('id', $questionIds)->get()->keyBy('id');
        $parentIds = $attemptQuestions->pluck('parent_question_id')->filter()
            ->merge($questions->pluck('parent_id')->filter())->unique()->all();
        $parents = $parentIds === [] ? collect()
            : Question::query()->whereIn('id', $parentIds)->get()->keyBy('id');
        $optionsByQuestion = QuestionOption::query()
            ->whereIn('question_id', $questionIds)
            ->get()
            ->groupBy('question_id');

        $serializedQuestions = $attemptQuestions->map(function (AttemptQuestion $aq) use ($questions, $optionsByQuestion, $graded, $parents): array {
            $question = $questions->get($aq->question_id);
            $options = $optionsByQuestion->get($aq->question_id, collect())->keyBy('id');
            $order = is_array($aq->option_order) ? $aq->option_order : [];
            if ($order === []) {
                $order = $options->keys()->all();
            }

            $serializedOptions = [];
            foreach ($order as $optionId) {
                $option = $options->get((int) $optionId);
                if ($option === null) {
                    continue;
                }
                $serialized = [
                    'id' => (int) $option->id,
                    'body_en' => $option->body_en,
                    'body_bn' => $option->body_bn,
                ];
                if ($graded) {
                    $serialized['is_correct'] = (bool) $option->is_correct;
                }
                $serializedOptions[] = $serialized;
            }

            $parentId = $aq->parent_question_id ?? $question?->parent_id;
            $passage = \App\Support\StudentQuestionSerializer::passageFromAttempt(
                $aq, $parentId !== null ? $parents->get($parentId) : null);
            $data = [
                'id' => (int) $aq->question_id,
                'attempt_question_id' => (int) $aq->id,
                'position' => (int) $aq->position,
                'parent_id' => $parentId !== null ? (int) $parentId : null,
                'type' => Question::normalizeType((string) ($aq->question_type ?? $question?->type ?? 'single_choice')),
                'difficulty' => $question?->difficulty,
                'subject_id' => $question?->subject_id !== null ? (int) $question->subject_id : null,
                'chapter_id' => $question?->chapter_id !== null ? (int) $question->chapter_id : null,
                'body_en' => $question?->body_en,
                'body_bn' => $question?->body_bn,
                'marks' => (float) ($aq->marks_snapshot ?? $question?->marks ?? 0),
                'negative_marks' => (float) ($aq->negative_marks_snapshot ?? $question?->negative_marks ?? 0),
                'numeric_unit' => $aq->numeric_unit_snapshot ?? $question?->numeric_unit,
                'numeric_tolerance' => ($aq->numeric_tolerance_snapshot ?? $question?->numeric_tolerance) !== null
                    ? (float) ($aq->numeric_tolerance_snapshot ?? $question->numeric_tolerance) : null,
                'passage_title_en' => $passage['passage_title_en'] ?? null,
                'passage_title_bn' => $passage['passage_title_bn'] ?? null,
                'passage_en' => $passage['passage_en'] ?? null,
                'passage_bn' => $passage['passage_bn'] ?? null,
                'passage' => $passage,
                'options' => $serializedOptions,
                'selected_option_ids' => array_map('intval', is_array($aq->selected_option_ids) ? $aq->selected_option_ids : []),
                'selected_numeric_answer' => $aq->numeric_answer !== null ? (float) $aq->numeric_answer : null,
                'flagged' => (bool) $aq->flagged,
            ];

            if ($graded) {
                $data['is_correct'] = $aq->is_correct === null ? null : (bool) $aq->is_correct;
                $data['awarded_marks'] = $aq->awarded_marks !== null ? (float) $aq->awarded_marks : null;
                $snapCorrect = $aq->correct_option_ids;
                $data['correct_option_ids'] = is_array($snapCorrect) && $snapCorrect !== []
                    ? array_map('intval', $snapCorrect)
                    : $options->filter(fn (QuestionOption $o) => (bool) $o->is_correct)
                        ->keys()->map(fn ($id) => (int) $id)->values()->all();
                $expectedNumeric = $aq->numeric_answer_snapshot ?? $question?->numeric_answer;
                $data['correct_numeric_answer'] = $expectedNumeric !== null ? (float) $expectedNumeric : null;
                $data['explanation_en'] = $question?->explanation_en;
                $data['explanation_bn'] = $question?->explanation_bn;
            }

            return $data;
        })->all();

        $data = [
            'id' => (int) $attempt->id,
            'exam_id' => $attempt->exam_id !== null ? (int) $attempt->exam_id : null,
            'mode' => $attempt->mode,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'question_count' => count($serializedQuestions),
            'current_index' => (int) ($attempt->current_index ?? 0),
            'server_now' => now()->toIso8601String(),
            'questions' => $serializedQuestions,
            // Passage groups in first-appearance order; each child in
            // `questions` also carries its own `passage` object.
            'passages' => collect($serializedQuestions)
                ->filter(fn ($q) => ($q['passage'] ?? null) !== null)
                ->groupBy('parent_id')
                ->map(fn ($group) => array_merge($group->first()['passage'], [
                    'question_ids' => $group->pluck('id')->all(),
                ]))
                ->values()->all(),
        ];

        $data['review_available'] = $reviewAvailable;
        $data['review_available_at'] = $reviewAvailableAt;
        if ($attempt->status === 'graded') {
            $data['result'] = $this->scoring->summary($attempt);
            $data['score'] = (float) ($attempt->score ?? 0);
            $data['max_score'] = (float) ($attempt->max_score ?? 0);
            $data['correct_count'] = (int) $attempt->correct_count;
            $data['wrong_count'] = (int) $attempt->wrong_count;
            $data['skipped_count'] = (int) $attempt->skipped_count;
            $answered = (int) $attempt->correct_count + (int) $attempt->wrong_count;
            $data['result']['accuracy'] = $answered > 0 ? round((int) $attempt->correct_count / $answered * 100, 2) : 0.0;
            $timeSeconds = ($attempt->submitted_at !== null && $attempt->started_at !== null)
                ? max(0, $attempt->submitted_at->diffInSeconds($attempt->started_at, absolute: true)) : null;
            $data['result']['time_seconds'] = $timeSeconds;
            $data['result']['avg_seconds_per_question'] = ($timeSeconds !== null && count($serializedQuestions) > 0)
                ? round($timeSeconds / count($serializedQuestions), 1) : null;
            if ($reviewAvailable) {
                $chapters = [];
                foreach ($serializedQuestions as $q) {
                    $key = $q['chapter_id'] ?? 0;
                    $chapters[$key] ??= ['chapter_id' => $q['chapter_id'], 'total' => 0, 'correct' => 0, 'wrong' => 0, 'skipped' => 0];
                    $chapters[$key]['total']++;
                    if (($q['is_correct'] ?? null) === true) $chapters[$key]['correct']++;
                    elseif (($q['is_correct'] ?? null) === false) $chapters[$key]['wrong']++;
                    else $chapters[$key]['skipped']++;
                }
                $data['result']['chapter_breakdown'] = array_values($chapters);
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function serializeSummary(ExamAttempt $attempt): array
    {
        return [
            'id' => (int) $attempt->id,
            'exam_id' => $attempt->exam_id !== null ? (int) $attempt->exam_id : null,
            'mode' => $attempt->mode,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'score' => $attempt->score !== null ? (float) $attempt->score : null,
            'max_score' => $attempt->max_score !== null ? (float) $attempt->max_score : null,
            'correct_count' => (int) $attempt->correct_count,
            'wrong_count' => (int) $attempt->wrong_count,
            'skipped_count' => (int) $attempt->skipped_count,
            'current_index' => (int) ($attempt->current_index ?? 0),
        ];
    }

    // ---- Scheduled/model detail + answer review --------------------------

    /** Window finished = ends_at set and passed. No ends_at = open-ended. */
    public static function windowFinished(Exam $exam): bool
    {
        return $exam->ends_at !== null && ! now()->lessThan($exam->ends_at);
    }

    /**
     * Review release state for a scheduled/model exam. Answers release
     * when the window finishes; an open-ended exam (no ends_at) releases
     * to a participant once their own attempt is graded (existing
     * serializeAttempt behaviour), so review is available then too.
     *
     * @return array{available: bool, available_at: ?string, window_finished: bool}
     */
    public static function reviewState(Exam $exam): array
    {
        $finished = self::windowFinished($exam);

        return [
            'available' => $finished || $exam->ends_at === null,
            'available_at' => (! $finished && $exam->ends_at !== null)
                ? $exam->ends_at->toIso8601String() : null,
            'window_finished' => $finished,
        ];
    }

    /**
     * Best graded attempt per participant, ranked (score desc, fastest,
     * earliest — same order as the leaderboard). Minimal columns only.
     *
     * @return list<array{user_id: int, attempt_id: int, score: float, max_score: float, duration_seconds: ?int, submitted_at: ?string}>
     */
    public function bestAttempts(Exam $exam): array
    {
        $driver = DB::connection()->getDriverName();
        $duration = $driver === 'mysql'
            ? 'TIMESTAMPDIFF(SECOND, started_at, submitted_at)'
            : "(strftime('%s', submitted_at) - strftime('%s', started_at))";
        $ranked = DB::table('exam_attempts')
            ->where('exam_id', $exam->id)->where('status', 'graded')->whereNull('invalidated_at')
            ->selectRaw("exam_attempts.id, exam_attempts.user_id, exam_attempts.score,
                exam_attempts.max_score, exam_attempts.submitted_at,
                {$duration} as duration_seconds,
                ROW_NUMBER() OVER (PARTITION BY user_id
                    ORDER BY score DESC, {$duration} ASC, submitted_at ASC, id ASC) as rn");
        $rows = DB::query()->fromSub($ranked, 'ranked')->where('rn', 1)
            ->orderByDesc('score')->orderBy('duration_seconds')
            ->orderBy('submitted_at')->orderBy('id')->get();

        return $rows->map(fn ($r): array => [
            'user_id' => (int) $r->user_id,
            'attempt_id' => (int) $r->id,
            'score' => (float) ($r->score ?? 0),
            'max_score' => (float) ($r->max_score ?? 0),
            'duration_seconds' => $r->duration_seconds !== null ? max(0, (int) $r->duration_seconds) : null,
            'submitted_at' => $r->submitted_at !== null ? date('c', strtotime((string) $r->submitted_at)) : null,
        ])->all();
    }

    /**
     * The viewer's result + rank for an exam (visible before the window
     * ends — only answers/explanations wait). Null when no graded attempt.
     *
     * @return ?array{attempt_id: int, score: float, max_score: float, rank: int, participants: int}
     */
    public function resultAndRank(Exam $exam, int $userId): ?array
    {
        $best = $this->bestAttempts($exam);
        foreach ($best as $i => $row) {
            if ($row['user_id'] === $userId) {
                return [
                    'attempt_id' => $row['attempt_id'],
                    'score' => $row['score'],
                    'max_score' => $row['max_score'],
                    'rank' => $i + 1,
                    'participants' => count($best),
                ];
            }
        }

        return null;
    }

    /**
     * Scheduled exam card/detail shape for one viewer: window state,
     * participation, own result/rank, review release (countdown target).
     * Never carries questions or answers.
     *
     * @return array<string, mixed>
     */
    public function serializeScheduled(Exam $exam, User $viewer): array
    {
        $attempts = ExamAttempt::query()
            ->where('exam_id', $exam->id)->where('user_id', $viewer->id)
            ->orderByDesc('id')->get();
        // An expired in-progress attempt auto-grades so result/review
        // reflect reality after the deadline.
        foreach ($attempts as $attempt) {
            if ($attempt->isExpired()) {
                $this->expireIfNeeded($attempt);
            }
        }
        $attempts = $attempts->map(fn (ExamAttempt $a) => $a->refresh());
        $review = self::reviewState($exam);
        $limit = (int) $exam->attempt_limit;
        $used = $attempts->count();
        $result = $this->resultAndRank($exam, (int) $viewer->id);
        $latest = $attempts->first();

        return array_merge(\App\Support\ExamSerializer::make($exam), [
            'window_finished' => $review['window_finished'],
            'participated' => $used > 0,
            'attempts_used' => $used,
            'attempts_remaining' => $limit > 0 ? max(0, $limit - $used) : null,
            'my_attempts' => $attempts->map(fn (ExamAttempt $a) => $this->serializeSummary($a))->all(),
            'latest_attempt_id' => $latest !== null ? (int) $latest->id : null,
            'result' => $result,
            'rank' => $result['rank'] ?? null,
            'participants' => $result['participants']
                ?? ExamAttempt::query()->where('exam_id', $exam->id)
                    ->where('status', 'graded')->whereNull('invalidated_at')
                    ->distinct()->count('user_id'),
            'review_available' => $review['available'] && $used > 0,
            'review_available_at' => $review['available_at'],
            'server_now' => now()->toIso8601String(),
        ]);
    }

    /**
     * Lock the user row (serializes attempt creation per user), auto-grade
     * expired in-progress attempts, and reject if one is still live.
     */
    private function lockUserAndClearExpired(int $userId): void
    {
        User::query()->lockForUpdate()->findOrFail($userId);

        $inProgress = ExamAttempt::query()
            ->where('user_id', $userId)
            ->where('status', 'in_progress')
            ->lockForUpdate()
            ->get();

        foreach ($inProgress as $existing) {
            if ($existing->isExpired()) {
                $this->scoring->grade($existing);
                continue;
            }

            throw new ApiException(
                'active_attempt_exists',
                409,
                'You already have an exam in progress.',
                'আপনার একটি পরীক্ষা ইতিমধ্যে চলমান আছে।',
                [
                    'attempt_id' => (int) $existing->id,
                    'attempt' => $this->serializeActiveAttempt($existing),
                ],
            );
        }
    }

    /**
     * Live-attempt payload for the conflict modal and the history list:
     * identity, bilingual title, deadline/remaining and progress, so the
     * client can offer Resume / End without another round-trip. Titles
     * come from the scheduled/model exam, else the requested subject or
     * level of an ad-hoc/practice attempt; drills/retries carry `source`
     * and null titles (client labels them). Never carries answers.
     *
     * @return array<string, mixed>
     */
    public function serializeActiveAttempt(ExamAttempt $attempt): array
    {
        $snapshot = is_array($attempt->config_snapshot) ? $attempt->config_snapshot : [];
        $requested = is_array($snapshot['requested'] ?? null) ? $snapshot['requested'] : [];
        $titleEn = null;
        $titleBn = null;
        if ($attempt->exam_id !== null) {
            $exam = Exam::query()->find($attempt->exam_id);
            $titleEn = $exam?->title_en;
            $titleBn = $exam?->title_bn;
        } elseif (! empty($requested['subject_id'])) {
            $subject = Subject::query()->find((int) $requested['subject_id']);
            $titleEn = $subject?->name_en;
            $titleBn = $subject?->name_bn;
        } elseif (! empty($requested['level_id'])) {
            $level = Level::query()->find((int) $requested['level_id']);
            $titleEn = $level?->name_en;
            $titleBn = $level?->name_bn;
        }

        $rows = AttemptQuestion::query()
            ->where('attempt_id', $attempt->id)
            ->get(['selected_option_ids', 'numeric_answer']);
        $answered = $rows->filter(fn (AttemptQuestion $aq): bool => (is_array($aq->selected_option_ids) && $aq->selected_option_ids !== [])
            || $aq->numeric_answer !== null)->count();

        return [
            'id' => (int) $attempt->id,
            'exam_id' => $attempt->exam_id !== null ? (int) $attempt->exam_id : null,
            'mode' => $attempt->mode,
            'status' => $attempt->status,
            'source' => $snapshot['source']
                ?? (isset($snapshot['retry_of_attempt_id']) ? 'retry_incorrect' : null),
            'title_en' => $titleEn,
            'title_bn' => $titleBn,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'server_now' => now()->toIso8601String(),
            'remaining_seconds' => $attempt->deadline_at !== null
                ? max(0, (int) now()->diffInSeconds($attempt->deadline_at, false))
                : null,
            'question_count' => $rows->count(),
            'answered_count' => $answered,
        ];
    }

    private function assertInProgress(ExamAttempt $attempt): void
    {
        if ($attempt->status === 'in_progress') {
            return;
        }

        [$code, $en, $bn] = match ($attempt->status) {
            'abandoned' => ['attempt_abandoned', 'This attempt was abandoned.', 'এই প্রচেষ্টা বাতিল করা হয়েছে।'],
            default => ['attempt_already_submitted', 'This attempt was already submitted.', 'এই প্রচেষ্টা ইতিমধ্যে জমা দেওয়া হয়েছে।'],
        };

        throw new ApiException($code, 422, $en, $bn, ['attempt_id' => (int) $attempt->id]);
    }

    /**
     * Random server-side selection of active, entitled questions.
     *
     * @param  array<string, mixed>  $config
     * @return Collection<int, Question>
     */
    private function selectQuestions(User $user, array $config, ?int $levelId, ?Exam $exam, int $questionCount): Collection
    {
        $subjectId = ! empty($config['subject_id']) ? (int) $config['subject_id'] : null;
        $chapterId = ! empty($config['chapter_id']) ? (int) $config['chapter_id'] : null;

        // Resolve the target level for entitlement + filtering.
        if ($levelId === null && $subjectId !== null) {
            $levelId = Subject::query()->whereKey($subjectId)->value('level_id');
            $levelId = $levelId !== null ? (int) $levelId : null;
        }
        if ($levelId === null && $chapterId !== null) {
            $chapterSubjectId = Chapter::query()->whereKey($chapterId)->value('subject_id');
            if ($chapterSubjectId !== null) {
                $levelId = Subject::query()->whereKey($chapterSubjectId)->value('level_id');
                $levelId = $levelId !== null ? (int) $levelId : null;
            }
        }

        // Active subscription scopes: null level = all levels.
        $subscriptionLevels = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now())
            ->pluck('level_id');
        // Staff (admin/root) preview every scope without a plan;
        // mirrors LearningController::entitledQuestions.
        $hasAllAccess = $subscriptionLevels->contains(null) || $user->isAdmin();
        $coveredLevels = $subscriptionLevels->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->all();

        // Pool candidates are top-level rows only: standalone questions
        // and passage parents (a group). Children are never selected
        // standalone; selecting a parent expands to all its children.
        $query = Question::query()
            ->whereNull('questions.parent_id')
            ->whereIn('questions.status', Question::LIVE_STATUSES)
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->select('questions.*')
            ->where(function ($q) use ($hasAllAccess, $coveredLevels): void {
                $q->whereIn('questions.access_scope', ['free', 'public']);
                if ($hasAllAccess) {
                    $q->orWhereIn('questions.access_scope', ['subscription', 'premium', 'paid']);
                } elseif ($coveredLevels !== []) {
                    $q->orWhere(function ($sub) use ($coveredLevels): void {
                        $sub->whereIn('questions.access_scope', ['subscription', 'premium', 'paid'])
                            ->whereIn('subjects.level_id', $coveredLevels);
                    });
                }
            });

        if ($chapterId !== null) {
            $query->where('questions.chapter_id', $chapterId);
        }
        if (! empty($config['chapter_ids']) && is_array($config['chapter_ids'])) {
            $query->whereIn('questions.chapter_id', array_map('intval', $config['chapter_ids']));
        }
        $query->where('subjects.is_active', true);
        // Inactive chapter/level/track questions are never served (S-41),
        // not just inactive subjects.
        $query->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->leftJoin('tracks', 'tracks.id', '=', 'levels.track_id')
            ->leftJoin('chapters', 'chapters.id', '=', 'questions.chapter_id')
            ->where('levels.is_active', true)
            ->where(fn ($q) => $q->whereNull('tracks.id')->orWhere('tracks.is_active', true))
            ->where(fn ($q) => $q->whereNull('questions.chapter_id')->orWhere('chapters.is_active', true));
        if (! empty($config['only_favourites'])) {
            // Favouriting a passage or any of its children selects the group.
            $favouriteIds = \App\Models\Favourite::query()->where('user_id', $user->id)
                ->pluck('question_id')->map(fn ($id) => (int) $id)->all();
            $query->where(fn ($q) => $q
                ->whereIn('questions.id', $favouriteIds === [] ? [0] : $favouriteIds)
                ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                    ->from('questions as fav_children')
                    ->whereColumn('fav_children.parent_id', 'questions.id')
                    ->whereIn('fav_children.id', $favouriteIds === [] ? [0] : $favouriteIds)));
        }
        if (! empty($config['only_wrong']) || ! empty($config['exclude_mastered'])) {
            $wrongIds = \App\Http\Controllers\Api\LearningController::wrongQuestionIds((int) $user->id);
            if (! empty($config['only_wrong'])) {
                // A wrong child selects its whole passage group.
                $query->where(fn ($q) => $q
                    ->whereIn('questions.id', $wrongIds === [] ? [0] : $wrongIds)
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                        ->from('questions as wrong_children')
                        ->whereColumn('wrong_children.parent_id', 'questions.id')
                        ->whereIn('wrong_children.id', $wrongIds === [] ? [0] : $wrongIds)));
            }
            if (! empty($config['exclude_mastered'])) {
                $mastered = \App\Http\Controllers\Api\LearningController::masteredQuestionIds((int) $user->id);
                if ($mastered !== []) {
                    // Standalone mastered questions drop out; a passage
                    // drops out only when every live child is mastered.
                    $query->where(fn ($q) => $q
                        ->whereNotIn('questions.id', $mastered)
                        ->where(fn ($w) => $w
                            ->where('questions.type', '!=', 'passage')
                            ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                                ->from('questions as live_children')
                                ->whereColumn('live_children.parent_id', 'questions.id')
                                ->whereIn('live_children.status', Question::LIVE_STATUSES)
                                ->whereNotIn('live_children.id', $mastered))));
                }
            }
        }
        if ($subjectId !== null) {
            $query->where('questions.subject_id', $subjectId);
        }
        if ($levelId !== null && $subjectId === null && $chapterId === null) {
            $query->where('subjects.level_id', $levelId);
        }
        if ($exam !== null && $exam->track_id !== null && $levelId === null && $subjectId === null && $chapterId === null) {
            $query->where('levels.track_id', $exam->track_id);
        }
        if (! empty($config['difficulty'])) {
            $query->where('questions.difficulty', $config['difficulty']);
        }

        // Fixed question set (bulk-import question_ids): the attached
        // rows in position order, still entitlement/live/taxonomy
        // filtered by the query above. A fixed child id selects its
        // passage group; a fixed passage expands to its children in
        // expandQuestions(). Order is shuffled per attempt below for
        // exam modes (groups stay together, children keep sort_order).
        $fixedRootIds = $exam !== null ? $this->fixedRootIds($exam) : null;
        if ($fixedRootIds !== null) {
            $query->whereIn('questions.id', $fixedRootIds === [] ? [0] : $fixedRootIds);
            $ids = $query->pluck('questions.id')->map(fn ($id) => (int) $id)->all();
            $ids = array_values(array_filter(
                $fixedRootIds, fn (int $id) => in_array($id, $ids, true)));
            $seed = (string) ($config['seed'] ?? bin2hex(random_bytes(16)));
            usort($ids, fn (int $a, int $b): int => strcmp(
                hash('sha256', $seed.':'.$a), hash('sha256', $seed.':'.$b)
            ));
            $byId = Question::query()->whereIn('id', $ids)->get()->keyBy('id');

            return collect($ids)->map(fn (int $id) => $byId->get($id))->filter()->values();
        }

        if (($config['randomize'] ?? true) === false && $exam === null) {
            // Deterministic order is a practice-only convenience; exam
            // papers never use it (V-3).
            $ids = $query->orderBy('questions.id')->pluck('questions.id')
                ->map(fn ($id) => (int) $id)->all();
        } else {
            // Per-attempt seeded shuffle over candidate ids.
            $seed = (string) ($config['seed'] ?? bin2hex(random_bytes(16)));
            $ids = $query->pluck('questions.id')->map(fn ($id) => (int) $id)->all();
            usort($ids, fn (int $a, int $b): int => strcmp(
                hash('sha256', $seed.':'.$a), hash('sha256', $seed.':'.$b)
            ));
        }

        // Greedy fill by answerable count: a passage group contributes
        // its live children; a group that would overshoot the
        // remaining count is skipped for a smaller candidate. If no
        // candidate fits exactly, the attempt may come up short
        // (exam mode then fails the required-count check).
        $sizes = $this->groupSizes($ids);
        $picked = [];
        $remaining = $questionCount;
        foreach ($ids as $id) {
            if ($remaining <= 0) {
                break;
            }
            $size = $sizes[$id] ?? 1;
            if ($size === 0 || $size > $remaining) {
                continue;
            }
            $picked[] = $id;
            $remaining -= $size;
        }
        if ($picked === []) {
            return collect();
        }
        $byId = Question::query()->whereIn('id', $picked)->get()->keyBy('id');

        return collect($picked)->map(fn (int $id) => $byId->get($id))->filter()->values();
    }

    /**
     * Answerable size per top-level candidate: live children for a
     * passage (0 when it has none live), 1 for a standalone question.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function groupSizes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $types = Question::query()->whereIn('id', $ids)->pluck('type', 'id');
        $childCounts = Question::query()->whereIn('parent_id', $ids)
            ->whereIn('status', Question::LIVE_STATUSES)
            ->groupBy('parent_id')->selectRaw('parent_id, COUNT(*) as c')
            ->pluck('c', 'parent_id');
        $sizes = [];
        foreach ($ids as $id) {
            $sizes[$id] = Question::normalizeType((string) ($types[$id] ?? '')) === 'passage'
                ? (int) ($childCounts[$id] ?? 0) : 1;
        }

        return $sizes;
    }

    /**
     * Fixed-set root ids for an exam in position order (child ids map
     * to their passage parent), or null when the exam is pooled.
     *
     * @return list<int>|null
     */
    private function fixedRootIds(Exam $exam): ?array
    {
        $rows = DB::table('exam_questions')->where('exam_id', $exam->id)
            ->orderBy('position')->orderBy('id')->pluck('question_id')
            ->map(fn ($id) => (int) $id)->all();
        if ($rows === []) {
            return null;
        }
        $parents = Question::query()->whereIn('id', $rows)->pluck('parent_id', 'id');
        $roots = [];
        foreach ($rows as $id) {
            $root = isset($parents[$id]) && $parents[$id] !== null ? (int) $parents[$id] : $id;
            if (! in_array($root, $roots, true)) {
                $roots[] = $root;
            }
        }

        return $roots;
    }

    /** Expanded answerable size of an exam's fixed set, null if pooled. */
    private function fixedSetSize(Exam $exam): ?int
    {
        $roots = $this->fixedRootIds($exam);
        if ($roots === null) {
            return null;
        }

        return (int) array_sum($this->groupSizes($roots));
    }

    /**
     * Expand selected rows to answerable questions: a passage parent
     * becomes its live children (sort_order), a child becomes its
     * whole live group, standalone questions pass through. Order of
     * first appearance is preserved; duplicates are dropped.
     *
     * @param  Collection<int, Question>  $questions
     * @return Collection<int, Question>
     */
    public function expandQuestions(Collection $questions): Collection
    {
        $rootIds = [];
        foreach ($questions as $question) {
            $rootId = $question->parent_id !== null
                ? (int) $question->parent_id : (int) $question->id;
            if (! in_array($rootId, $rootIds, true)) {
                $rootIds[] = $rootId;
            }
        }
        if ($rootIds === []) {
            return collect();
        }
        $roots = Question::query()->whereIn('id', $rootIds)->get()->keyBy('id');
        $childrenByParent = Question::query()->whereIn('parent_id', $rootIds)
            ->whereIn('status', Question::LIVE_STATUSES)
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('parent_id');

        $expanded = collect();
        $seen = [];
        foreach ($rootIds as $rootId) {
            $root = $roots->get($rootId);
            if ($root === null) {
                continue;
            }
            $members = $root->isPassage()
                ? $childrenByParent->get($rootId, collect())
                : collect([$root]);
            foreach ($members as $member) {
                if (! isset($seen[$member->id])) {
                    $seen[$member->id] = true;
                    $expanded->push($member);
                }
            }
        }

        return $expanded->values();
    }

    /**
     * @param  Collection<int, Question>  $questions
     * @param  array<string, mixed>  $snapshot
     */
    private function createAttempt(
        User $user,
        Collection $questions,
        string $mode,
        int $durationMinutes,
        ?int $examId,
        array $snapshot,
        bool $negativeMarking = true,
        $deadlineCap = null,
    ): ExamAttempt {
        $questions = $this->expandQuestions($questions);
        $now = now();
        $deadline = $now->copy()->addMinutes($durationMinutes);
        if ($deadlineCap !== null && $deadline->greaterThan($deadlineCap)) {
            $deadline = $deadlineCap->copy(); // never past the exam window (S-32)
        }
        $attempt = ExamAttempt::create([
            'user_id' => $user->id,
            'exam_id' => $examId,
            'mode' => $mode,
            'status' => 'in_progress',
            'started_at' => $now,
            'deadline_at' => $deadline,
            'config_snapshot' => $snapshot,
            'negative_marking' => $negativeMarking,
        ]);

        $optionsByQuestion = QuestionOption::query()
            ->whereIn('question_id', $questions->pluck('id')->all())
            ->orderBy('sort_order')
            ->get()
            ->groupBy('question_id');
        $parentIds = $questions->pluck('parent_id')->filter()->unique()->all();
        $parents = $parentIds === [] ? collect()
            : Question::query()->whereIn('id', $parentIds)->get()->keyBy('id');

        $position = 1;
        foreach ($questions as $question) {
            $optionIds = $optionsByQuestion->get($question->id, collect())
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            for ($i = count($optionIds) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$optionIds[$i], $optionIds[$j]] = [$optionIds[$j], $optionIds[$i]];
            }
            $correctIds = $optionsByQuestion->get($question->id, collect())
                ->filter(fn (QuestionOption $o) => (bool) $o->is_correct)
                ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            $parent = $question->parent_id !== null ? $parents->get($question->parent_id) : null;
            AttemptQuestion::create([
                'attempt_id' => $attempt->id,
                'question_id' => $question->id,
                'position' => $position++,
                'option_order' => $optionIds,
                'selected_option_ids' => [],
                'flagged' => false,
                'question_type' => Question::normalizeType($question->type),
                'marks_snapshot' => $question->marks,
                'negative_marks_snapshot' => $question->negative_marks,
                'correct_option_ids' => $correctIds,
                'numeric_answer_snapshot' => $question->numeric_answer,
                'numeric_tolerance_snapshot' => $question->numeric_tolerance,
                'numeric_unit_snapshot' => $question->numeric_unit,
                // Passage snapshot: later stimulus edits never rewrite
                // a running or graded attempt.
                'parent_question_id' => $parent !== null ? (int) $parent->id : null,
                'passage_title_en_snapshot' => $parent?->passage_title_en,
                'passage_title_bn_snapshot' => $parent?->passage_title_bn,
                'passage_en_snapshot' => $parent?->passage_en,
                'passage_bn_snapshot' => $parent?->passage_bn,
                'passage_body_en_snapshot' => $parent?->body_en,
                'passage_body_bn_snapshot' => $parent?->body_bn,
            ]);
        }

        return $attempt->refresh();
    }
}
