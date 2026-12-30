<?php

namespace App\Services;

use App\Models\AttemptQuestion;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Support\Facades\DB;

/**
 * Exam grading.
 *
 * Rules (server-side only; correct answers never leave the server before
 * grading):
 *  - single_choice / true_false: the selected set must be exactly the one
 *    correct option.
 *  - multiple_choice: exact set match — no partial credit, extra or missing
 *    selections are wrong.
 *  - numeric: |answer - numeric_answer| <= tolerance, where the
 *    question's numeric_tolerance (snapshotted at attempt start) wins
 *    when set; otherwise max(0.001, 0.1% of the expected answer).
 *  - Correct: +marks. Wrong: -negative_marks. Skipped (no answer): 0.
 *    The total is the raw sum and may go below zero.
 *  - Marks/negative_marks are read from the question row at grading time.
 */
class ScoringService
{
    public const NUMERIC_TOLERANCE = 0.001;

    /**
     * Pure evaluation of one answer. Kept framework-free for unit tests.
     *
     * @param  list<int|string>  $correctOptionIds
     * @param  list<int|string>|null  $selectedOptionIds
     * @return array{answered: bool, is_correct: bool|null}
     */
    public static function evaluate(
        string $type,
        array $correctOptionIds,
        ?array $selectedOptionIds,
        float|int|string|null $numericAnswer,
        float|int|string|null $expectedNumericAnswer,
        float|int|string|null $numericTolerance = null,
    ): array {
        if ($type === 'numeric') {
            if ($numericAnswer === null || $numericAnswer === '') {
                return ['answered' => false, 'is_correct' => null];
            }
            if ($expectedNumericAnswer === null || $expectedNumericAnswer === '') {
                // Misconfigured question: never punish the student.
                return ['answered' => true, 'is_correct' => false];
            }

            $tolerance = $numericTolerance !== null && $numericTolerance !== ''
                ? abs((float) $numericTolerance)
                : max(self::NUMERIC_TOLERANCE, abs((float) $expectedNumericAnswer) * 0.001);
            $correct = abs((float) $numericAnswer - (float) $expectedNumericAnswer) <= $tolerance;

            return ['answered' => true, 'is_correct' => $correct];
        }

        $selected = self::normalizeIds($selectedOptionIds ?? []);
        if ($selected === []) {
            return ['answered' => false, 'is_correct' => null];
        }

        $correctIds = self::normalizeIds($correctOptionIds);
        sort($selected);
        sort($correctIds);

        return ['answered' => true, 'is_correct' => $selected === $correctIds];
    }

    /**
     * Grade an attempt in a transaction and persist per-question results.
     * Idempotent: an already-graded attempt returns its stored summary
     * unchanged.
     *
     * @return array{score: float, max_score: float, correct_count: int, wrong_count: int, skipped_count: int}
     */
    public function grade(ExamAttempt $attempt): array
    {
        return DB::transaction(function () use ($attempt): array {
            /** @var ExamAttempt $locked */
            $locked = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($locked->status === 'graded') {
                return $this->summary($locked);
            }

            $attemptQuestions = AttemptQuestion::query()
                ->where('attempt_id', $locked->id)
                ->orderBy('position')
                ->lockForUpdate()
                ->get();

            $questionIds = $attemptQuestions->pluck('question_id')->all();
            $questions = Question::query()->whereIn('id', $questionIds)->get()->keyBy('id');
            $correctByQuestion = QuestionOption::query()
                ->whereIn('question_id', $questionIds)
                ->where('is_correct', true)
                ->get()
                ->groupBy('question_id')
                ->map(fn ($options) => $options->pluck('id')->all());

            $score = 0.0;
            $maxScore = 0.0;
            $correct = 0;
            $wrong = 0;
            $skipped = 0;

            foreach ($attemptQuestions as $attemptQuestion) {
                $question = $questions->get($attemptQuestion->question_id);
                if ($question === null) {
                    // Question deleted mid-attempt: count as skipped, no penalty.
                    $skipped++;
                    $attemptQuestion->forceFill(['is_correct' => null, 'awarded_marks' => 0])->save();
                    continue;
                }

                // Snapshot values captured at attempt start win over live
                // question edits (S-35); legacy rows fall back to live.
                $marks = (float) ($attemptQuestion->marks_snapshot ?? $question->marks ?? 1);
                $negative = abs((float) ($attemptQuestion->negative_marks_snapshot ?? $question->negative_marks ?? 0));
                if (! ($locked->negative_marking ?? true)) {
                    $negative = 0.0;
                }
                $type = \App\Models\Question::normalizeType((string) ($attemptQuestion->question_type ?? $question->type));
                if ($type === 'passage') {
                    // Passage parents are stimulus only, never answerable.
                    $skipped++;
                    $attemptQuestion->forceFill(['is_correct' => null, 'awarded_marks' => 0])->save();
                    continue;
                }
                $expectedNumeric = $attemptQuestion->numeric_answer_snapshot ?? $question->numeric_answer ?? null;
                if ($type === 'numeric' && $expectedNumeric === null) {
                    // Misconfigured numeric: excluded from max, never punished.
                    $skipped++;
                    $attemptQuestion->forceFill(['is_correct' => null, 'awarded_marks' => 0])->save();
                    continue;
                }
                $maxScore += $marks;

                $selected = $attemptQuestion->selected_option_ids;
                if (is_string($selected)) {
                    $selected = json_decode($selected, true);
                }

                $snapshotCorrect = $attemptQuestion->correct_option_ids;
                if (is_string($snapshotCorrect)) {
                    $snapshotCorrect = json_decode($snapshotCorrect, true);
                }
                $result = self::evaluate(
                    $type,
                    is_array($snapshotCorrect) && $snapshotCorrect !== []
                        ? $snapshotCorrect
                        : $correctByQuestion->get($question->id, []),
                    is_array($selected) ? $selected : null,
                    $attemptQuestion->numeric_answer,
                    $expectedNumeric,
                    $attemptQuestion->numeric_tolerance_snapshot ?? $question->numeric_tolerance ?? null,
                );

                if (! $result['answered']) {
                    $skipped++;
                    $awarded = 0.0;
                } elseif ($result['is_correct']) {
                    $correct++;
                    $awarded = $marks;
                } else {
                    $wrong++;
                    $awarded = -$negative;
                }

                $score += $awarded;
                $attemptQuestion->forceFill([
                    'is_correct' => $result['is_correct'],
                    'awarded_marks' => round($awarded, 2),
                ])->save();
            }

            $locked->forceFill([
                'status' => 'graded',
                'submitted_at' => $locked->submitted_at ?? now(),
                'score' => round($score, 2),
                'max_score' => round($maxScore, 2),
                'correct_count' => $correct,
                'wrong_count' => $wrong,
                'skipped_count' => $skipped,
            ])->save();

            $attempt->forceFill($locked->getAttributes());

            return $this->summary($locked);
        });
    }

    /** @return array{score: float, max_score: float, correct_count: int, wrong_count: int, skipped_count: int} */
    public function summary(ExamAttempt $attempt): array
    {
        return [
            'score' => (float) ($attempt->score ?? 0),
            'max_score' => (float) ($attempt->max_score ?? 0),
            'correct_count' => (int) ($attempt->correct_count ?? 0),
            'wrong_count' => (int) ($attempt->wrong_count ?? 0),
            'skipped_count' => (int) ($attempt->skipped_count ?? 0),
        ];
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private static function normalizeIds(array $ids): array
    {
        $normalized = array_map(fn ($id): int => (int) $id, $ids);

        return array_values(array_unique($normalized));
    }
}
