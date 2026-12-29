<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Track > level > subject > chapter ancestry for questions.
 *
 * Questions only store subject_id/chapter_id; track/level are always
 * derived through subject.level.track. This helper is the single place
 * that validates a (possibly partial) cascade selection — import
 * defaults, explicit item ids, editor track/level picks and AI-import
 * defaults all funnel through it so they can never disagree.
 */
final class QuestionCascade
{
    public const FIELDS = ['track_id', 'level_id', 'subject_id', 'chapter_id'];

    /**
     * Normalize + validate an import `defaults` bag.
     *
     * @return array{0: array{track_id: ?int, level_id: ?int, subject_id: ?int, chapter_id: ?int},
     *               1: list<array{index: int, field: string, message: string, path: string}>}
     *         Resolved ids (null when absent/unusable) and global errors
     *         (index -1, field "defaults.<field>").
     */
    public static function normalizeDefaults(mixed $raw): array
    {
        $defaults = array_fill_keys(self::FIELDS, null);
        $errors = [];

        if ($raw === null) {
            return [$defaults, $errors];
        }
        if (! is_array($raw)) {
            $errors[] = self::error(-1, 'defaults', 'defaults must be an object with track_id, level_id, subject_id and/or chapter_id.');

            return [$defaults, $errors];
        }

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $raw) || $raw[$field] === null || $raw[$field] === '') {
                continue;
            }
            $id = self::positiveInt($raw[$field]);
            if ($id === null) {
                $errors[] = self::error(-1, 'defaults.'.$field, "defaults.{$field} must be a positive integer or null.");
                continue;
            }
            $defaults[$field] = $id;
        }

        // Existence + ancestry coherence of the defaults themselves.
        foreach (self::check($defaults['track_id'], $defaults['level_id'], $defaults['subject_id'], $defaults['chapter_id']) as $field => $message) {
            $errors[] = self::error(-1, 'defaults.'.$field, $message);
        }

        return [$defaults, $errors];
    }

    /**
     * Validate a partial cascade: every supplied id must exist and sit
     * inside the supplied ancestors (chapter -> subject -> level -> track).
     *
     * @return array<string, string> field => message (first problem per field)
     */
    public static function check(?int $trackId, ?int $levelId, ?int $subjectId, ?int $chapterId): array
    {
        $errors = [];

        $level = $levelId !== null
            ? DB::table('levels')->where('id', $levelId)->first(['id', 'track_id'])
            : null;
        if ($levelId !== null && $level === null) {
            $errors['level_id'] = 'The selected level does not exist.';
        }
        if ($trackId !== null && ! DB::table('tracks')->where('id', $trackId)->exists()) {
            $errors['track_id'] = 'The selected track does not exist.';
        } elseif ($trackId !== null && $level !== null && (int) $level->track_id !== $trackId) {
            $errors['level_id'] = 'Level does not belong to the selected track.';
        }

        $subject = $subjectId !== null ? self::subjectAncestry($subjectId) : null;
        if ($subjectId !== null && $subject === null) {
            $errors['subject_id'] = 'The selected subject does not exist.';
        } elseif ($subject !== null) {
            if ($levelId !== null && $subject['level_id'] !== $levelId) {
                $errors['subject_id'] = 'Subject does not belong to the selected level.';
            } elseif ($trackId !== null && $subject['track_id'] !== $trackId) {
                $errors['subject_id'] = 'Subject does not belong to the selected track.';
            }
        }

        $chapter = $chapterId !== null ? self::chapterAncestry($chapterId) : null;
        if ($chapterId !== null && $chapter === null) {
            $errors['chapter_id'] = 'The selected chapter does not exist.';
        } elseif ($chapter !== null) {
            if ($subjectId !== null && $chapter['subject_id'] !== $subjectId) {
                $errors['chapter_id'] = 'Chapter does not belong to the subject.';
            } elseif ($levelId !== null && $chapter['level_id'] !== $levelId) {
                $errors['chapter_id'] = 'Chapter does not belong to the selected level.';
            } elseif ($trackId !== null && $chapter['track_id'] !== $trackId) {
                $errors['chapter_id'] = 'Chapter does not belong to the selected track.';
            }
        }

        return $errors;
    }

    /** @return array{track_id: int, level_id: int, subject_id: int}|null */
    public static function subjectAncestry(int $subjectId): ?array
    {
        $row = DB::table('subjects')
            ->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->where('subjects.id', $subjectId)
            ->first(['subjects.id as subject_id', 'subjects.level_id', 'levels.track_id']);

        return $row === null ? null : [
            'track_id' => (int) $row->track_id,
            'level_id' => (int) $row->level_id,
            'subject_id' => (int) $row->subject_id,
        ];
    }

    /** @return array{track_id: int, level_id: int, subject_id: int, chapter_id: int}|null */
    public static function chapterAncestry(int $chapterId): ?array
    {
        $row = DB::table('chapters')
            ->join('subjects', 'subjects.id', '=', 'chapters.subject_id')
            ->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->where('chapters.id', $chapterId)
            ->first(['chapters.id as chapter_id', 'chapters.subject_id', 'subjects.level_id', 'levels.track_id']);

        return $row === null ? null : [
            'track_id' => (int) $row->track_id,
            'level_id' => (int) $row->level_id,
            'subject_id' => (int) $row->subject_id,
            'chapter_id' => (int) $row->chapter_id,
        ];
    }

    /**
     * Resolve a subject slug, scoped by level/track when known. Slugs are
     * only unique within a level, so an unscoped slug matching several
     * subjects is an error rather than a guess.
     *
     * @return array{0: ?int, 1: ?string} [subject id, error message]
     */
    public static function resolveSubjectSlug(string $slug, ?int $levelId, ?int $trackId): array
    {
        $query = DB::table('subjects')
            ->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->where('subjects.slug', $slug);
        if ($levelId !== null) {
            $query->where('subjects.level_id', $levelId);
        } elseif ($trackId !== null) {
            $query->where('levels.track_id', $trackId);
        }
        $ids = $query->pluck('subjects.id')->map(fn ($id) => (int) $id)->all();

        return match (count($ids)) {
            1 => [$ids[0], null],
            0 => [null, "No subject with slug \"{$slug}\" exists in the selected track/level."],
            default => [null, "Subject slug \"{$slug}\" matches multiple subjects; select a track/level or use subject_id."],
        };
    }

    /**
     * Resolve a chapter slug, scoped by subject (preferred), else
     * level/track. Chapter slugs are only unique within a subject.
     *
     * @return array{0: ?int, 1: ?string} [chapter id, error message]
     */
    public static function resolveChapterSlug(string $slug, ?int $subjectId, ?int $levelId, ?int $trackId): array
    {
        $query = DB::table('chapters')
            ->join('subjects', 'subjects.id', '=', 'chapters.subject_id')
            ->join('levels', 'levels.id', '=', 'subjects.level_id')
            ->where('chapters.slug', $slug);
        if ($subjectId !== null) {
            $query->where('chapters.subject_id', $subjectId);
        } elseif ($levelId !== null) {
            $query->where('subjects.level_id', $levelId);
        } elseif ($trackId !== null) {
            $query->where('levels.track_id', $trackId);
        }
        $ids = $query->pluck('chapters.id')->map(fn ($id) => (int) $id)->all();

        return match (count($ids)) {
            1 => [$ids[0], null],
            0 => [null, "No chapter with slug \"{$slug}\" exists in the selected subject/level/track."],
            default => [null, "Chapter slug \"{$slug}\" matches multiple chapters; select a subject or use chapter_id."],
        };
    }

    /** Positive int from int / numeric string input, else null. */
    public static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $int = (int) trim($value);

            return $int > 0 ? $int : null;
        }

        return null;
    }

    /** @return array{index: int, field: string, message: string, path: string} */
    public static function error(int $index, string $field, string $message): array
    {
        return [
            'index' => $index,
            'field' => $field,
            'message' => $message,
            'path' => $index >= 0 ? "questions.{$index}.{$field}" : $field,
        ];
    }
}
