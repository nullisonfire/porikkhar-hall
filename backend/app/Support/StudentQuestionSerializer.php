<?php

namespace App\Support;

use App\Models\AttemptQuestion;
use App\Models\Question;
use Illuminate\Support\Collection;

/**
 * Student-facing question shapes (bank / wrong / favourites / reveal /
 * scheduled review). Passage parents carry the stimulus plus nested
 * answerable children under `questions` (alias `children`); children
 * carry `parent_id` and a `passage` object so clients can group them.
 *
 * Answer safety: with $reveal=false this NEVER emits is_correct,
 * correct_option_ids, correct_numeric_answer or explanations. Reveal
 * callers must have already passed their gating (entitlement, running
 * attempt / unreleased scheduled window checks).
 */
class StudentQuestionSerializer
{
    /** @return array{parent_id: int, title_en: ?string, title_bn: ?string, passage_title_en: ?string, passage_title_bn: ?string, passage_en: ?string, passage_bn: ?string, body_en: ?string, body_bn: ?string}|null */
    public static function passagePayload(?Question $parent): ?array
    {
        if ($parent === null) {
            return null;
        }

        return [
            'parent_id' => (int) $parent->id,
            'title_en' => $parent->passage_title_en,
            'title_bn' => $parent->passage_title_bn,
            'passage_title_en' => $parent->passage_title_en,
            'passage_title_bn' => $parent->passage_title_bn,
            'passage_en' => $parent->passage_en,
            'passage_bn' => $parent->passage_bn,
            'body_en' => $parent->body_en,
            'body_bn' => $parent->body_bn,
        ];
    }

    /**
     * Passage for an attempt question: the snapshot taken at attempt
     * start wins over the live parent row.
     */
    public static function passageFromAttempt(AttemptQuestion $aq, ?Question $parent): ?array
    {
        if ($aq->parent_question_id === null && $parent === null) {
            return null;
        }
        if ($aq->passage_en_snapshot === null && $aq->passage_bn_snapshot === null
            && $aq->passage_title_en_snapshot === null && $aq->passage_title_bn_snapshot === null
            && $aq->passage_body_en_snapshot === null && $aq->passage_body_bn_snapshot === null) {
            return self::passagePayload($parent);
        }

        return [
            'parent_id' => $aq->parent_question_id !== null ? (int) $aq->parent_question_id
                : ($parent !== null ? (int) $parent->id : null),
            'title_en' => $aq->passage_title_en_snapshot,
            'title_bn' => $aq->passage_title_bn_snapshot,
            'passage_title_en' => $aq->passage_title_en_snapshot,
            'passage_title_bn' => $aq->passage_title_bn_snapshot,
            'passage_en' => $aq->passage_en_snapshot,
            'passage_bn' => $aq->passage_bn_snapshot,
            'body_en' => $aq->passage_body_en_snapshot,
            'body_bn' => $aq->passage_body_bn_snapshot,
        ];
    }

    /**
     * @param  Collection<int, mixed>|iterable<mixed>  $options  QuestionOption models or DB rows
     * @param  list<array<string, mixed>>|null  $children  serialized children for a passage parent
     * @return array<string, mixed>
     */
    public static function question(
        Question $q,
        $options = [],
        ?Question $parent = null,
        bool $reveal = false,
        ?array $children = null,
    ): array {
        $passage = $q->isPassage() ? self::passagePayload($q) : self::passagePayload($parent);
        $optionRows = collect($options)->map(function ($o) use ($reveal): array {
            $row = [
                'id' => (int) $o->id,
                'body_en' => $o->body_en,
                'body_bn' => $o->body_bn,
            ];
            if ($reveal) {
                $row['is_correct'] = (bool) $o->is_correct;
            }

            return $row;
        })->values()->all();

        $data = [
            'id' => (int) $q->id,
            'parent_id' => $q->parent_id !== null ? (int) $q->parent_id : null,
            'type' => Question::normalizeType($q->type),
            'difficulty' => $q->difficulty,
            'subject_id' => $q->subject_id !== null ? (int) $q->subject_id : null,
            'chapter_id' => $q->chapter_id !== null ? (int) $q->chapter_id : null,
            'body_en' => $q->body_en,
            'body_bn' => $q->body_bn,
            'marks' => (float) $q->marks,
            'negative_marks' => (float) $q->negative_marks,
            'sort_order' => (int) ($q->sort_order ?? 0),
            'numeric_unit' => $q->numeric_unit,
            'numeric_tolerance' => $q->numeric_tolerance !== null ? (float) $q->numeric_tolerance : null,
            'image_url' => $q->image_url ?? null,
            // Flat passage fields (own row for a parent, parent's for a child).
            'passage_title_en' => $passage['passage_title_en'] ?? null,
            'passage_title_bn' => $passage['passage_title_bn'] ?? null,
            'passage_en' => $passage['passage_en'] ?? null,
            'passage_bn' => $passage['passage_bn'] ?? null,
            'passage' => $passage,
            'options' => $optionRows,
        ];

        if ($q->isPassage()) {
            $kids = $children ?? [];
            $data['questions'] = $kids;
            $data['children'] = $kids;
            $data['child_count'] = count($kids);
            $data['total_marks'] = round(collect($kids)->sum(fn ($c) => (float) ($c['marks'] ?? 0)), 2);
        }

        if ($reveal && ! $q->isPassage()) {
            $data['correct_option_ids'] = collect($options)
                ->filter(fn ($o) => (bool) $o->is_correct)
                ->map(fn ($o) => (int) $o->id)->values()->all();
            $data['correct_numeric_answer'] = $q->numeric_answer !== null
                ? (float) $q->numeric_answer : null;
            $data['explanation_en'] = $q->explanation_en;
            $data['explanation_bn'] = $q->explanation_bn;
        }

        return $data;
    }

    /**
     * Serialize a page of top-level/child questions, batch-loading
     * passage children (+ their options) and child parents so groups
     * arrive complete in one payload.
     *
     * @param  Collection<int, Question>  $questions
     * @return list<array<string, mixed>>
     */
    public static function many(Collection $questions, bool $reveal = false): array
    {
        $parentIds = $questions->filter(fn (Question $q) => $q->isPassage())->pluck('id')->all();
        $childrenByParent = collect();
        $optionsByQuestion = collect();
        if ($parentIds !== []) {
            $children = Question::query()->whereIn('parent_id', $parentIds)
                ->orderBy('sort_order')->orderBy('id')->get();
            $childrenByParent = $children->groupBy('parent_id');
            $optionsByQuestion = \App\Models\QuestionOption::query()
                ->whereIn('question_id', $children->pluck('id')->all())
                ->orderBy('sort_order')->get()->groupBy('question_id');
        }
        $neededParentIds = $questions->pluck('parent_id')->filter()
            ->diff($questions->pluck('id'))->unique()->all();
        $parents = $neededParentIds === [] ? collect()
            : Question::query()->whereIn('id', $neededParentIds)->get()->keyBy('id');
        $ownOptions = \App\Models\QuestionOption::query()
            ->whereIn('question_id', $questions->pluck('id')->all())
            ->orderBy('sort_order')->get()->groupBy('question_id');

        return $questions->map(function (Question $q) use ($childrenByParent, $optionsByQuestion, $parents, $ownOptions, $reveal): array {
            $kids = null;
            if ($q->isPassage()) {
                $kids = $childrenByParent->get($q->id, collect())
                    ->map(fn (Question $child) => self::question(
                        $child, $optionsByQuestion->get($child->id, collect()), $q, $reveal))
                    ->values()->all();
            }

            return self::question(
                $q,
                $ownOptions->get($q->id, collect()),
                $q->parent_id !== null ? $parents->get($q->parent_id) : null,
                $reveal,
                $kids,
            );
        })->values()->all();
    }
}
