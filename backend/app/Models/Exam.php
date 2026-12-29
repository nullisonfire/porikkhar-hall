<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class Exam extends Model
{
    protected $fillable = ['title_en', 'title_bn', 'mode', 'track_id', 'level_id', 'starts_at', 'ends_at', 'duration_minutes', 'question_count', 'negative_marking', 'leaderboard_enabled', 'attempt_limit', 'status', 'created_by'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'duration_minutes' => 'integer',
            'question_count' => 'integer',
            'negative_marking' => 'boolean',
            'leaderboard_enabled' => 'boolean',
            'attempt_limit' => 'integer',
        ];
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    /** Fixed question set (bulk-import question_ids); empty = pooled selection. */
    public function questions(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'exam_questions')
            ->withPivot('position')->withTimestamps()->orderBy('exam_questions.position');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }
}
