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

    protected $fillable = ['chapter_id', 'subject_id', 'type', 'difficulty', 'access_scope', 'status', 'body_en', 'body_bn', 'explanation_en', 'explanation_bn', 'marks', 'negative_marks', 'numeric_answer', 'created_by', 'image_attachment_id', 'image_url', 'source', 'tags'];

    protected function casts(): array
    {
        return [
            'marks' => 'decimal:2',
            'negative_marks' => 'decimal:2',
            'numeric_answer' => 'decimal:4',
            'tags' => 'array',
        ];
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
