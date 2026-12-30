<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

/**
 * NOTE: options.is_correct / numeric_answer / explanations must never be
 * serialized to students before grading; controllers serialize safely.
 */
class Question extends Model
{
    /** Statuses students can actually sit: "published" (import/editor
     *  vocabulary) and "active" are the same live state. Every pool,
     *  count and entitlement query must use this list, never a bare
     *  status = 'active', or published imports silently vanish. */
    public const LIVE_STATUSES = ['active', 'published'];

    /** Canonical question types. Aliases below are accepted on input
     *  and normalized to these before storage. */
    public const TYPES = ['single_choice', 'multiple_choice', 'true_false', 'numeric', 'passage'];

    /** Types a passage child (or any answerable question) may have. */
    public const CHILD_TYPES = ['single_choice', 'multiple_choice', 'true_false', 'numeric'];

    public const TYPE_ALIASES = [
        'mcq' => 'single_choice',
        'single' => 'single_choice',
        'multiple' => 'multiple_choice',
    ];

    public static function normalizeType(?string $type): string
    {
        $type = strtolower(trim((string) $type));

        return self::TYPE_ALIASES[$type] ?? ($type !== '' ? $type : 'single_choice');
    }

    public function isPassage(): bool
    {
        return $this->type === 'passage';
    }

    protected $fillable = ['parent_id', 'sort_order', 'passage_title_en', 'passage_title_bn', 'passage_en', 'passage_bn', 'numeric_tolerance', 'numeric_unit', 'chapter_id', 'subject_id', 'type', 'difficulty', 'access_scope', 'status', 'body_en', 'body_bn', 'explanation_en', 'explanation_bn', 'marks', 'negative_marks', 'numeric_answer', 'created_by', 'image_attachment_id', 'image_url', 'source', 'tags'];

    protected function casts(): array
    {
        return [
            'marks' => 'decimal:2',
            'negative_marks' => 'decimal:2',
            'numeric_answer' => 'decimal:4',
            'numeric_tolerance' => 'decimal:4',
            'parent_id' => 'integer',
            'sort_order' => 'integer',
            'tags' => 'array',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Question::class, 'parent_id');
    }

    /** Passage children in display order (empty for non-passages). */
    public function children(): HasMany
    {
        return $this->hasMany(Question::class, 'parent_id')
            ->orderBy('sort_order')->orderBy('id');
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('sort_order');
    }

    public function favourites(): HasMany
    {
        return $this->hasMany(Favourite::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(QuestionReport::class);
    }

    public function attemptQuestions(): HasMany
    {
        return $this->hasMany(AttemptQuestion::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function scopeFree(Builder $query): Builder
    {
        return $query->where('access_scope', 'free');
    }

    public function isFree(): bool
    {
        return $this->access_scope === 'free';
    }
}
