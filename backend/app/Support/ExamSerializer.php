<?php

namespace App\Support;

use App\Models\Exam;

/** Public/admin shape of a scheduled/model exam. Never carries questions. */
class ExamSerializer
{
    /** @return array<string, mixed> */
    public static function make(Exam $exam): array
    {
        $now = now();
        $isOpen = $exam->status === 'active'
            && ($exam->starts_at === null || ! $now->lessThan($exam->starts_at))
            && ($exam->ends_at === null || ! $now->greaterThan($exam->ends_at));

        return [
            'id' => (int) $exam->id,
            'title_en' => $exam->title_en,
            'title_bn' => $exam->title_bn,
            'mode' => $exam->mode,
            'track_id' => $exam->track_id !== null ? (int) $exam->track_id : null,
            'level_id' => $exam->level_id !== null ? (int) $exam->level_id : null,
            'starts_at' => $exam->starts_at?->toIso8601String(),
            'ends_at' => $exam->ends_at?->toIso8601String(),
            'duration_minutes' => (int) $exam->duration_minutes,
            'question_count' => (int) $exam->question_count,
            'negative_marking' => (bool) $exam->negative_marking,
            'leaderboard_enabled' => (bool) $exam->leaderboard_enabled,
            'attempt_limit' => (int) $exam->attempt_limit,
            'status' => $exam->status,
            'is_open' => $isOpen,
            'server_now' => $now->toIso8601String(),
            'created_at' => $exam->created_at?->toIso8601String(),
            'updated_at' => $exam->updated_at?->toIso8601String(),
        ];
    }
}
