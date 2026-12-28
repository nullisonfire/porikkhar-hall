<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamAttempt extends Model
{
    protected $fillable = ['user_id', 'exam_id', 'mode', 'status', 'started_at', 'deadline_at', 'submitted_at', 'score', 'max_score', 'correct_count', 'wrong_count', 'skipped_count', 'idempotency_key', 'config_snapshot', 'current_index', 'invalidated_by', 'invalidated_at', 'invalidation_reason', 'negative_marking'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'submitted_at' => 'datetime',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'correct_count' => 'integer',
            'wrong_count' => 'integer',
            'skipped_count' => 'integer',
            'config_snapshot' => 'array',
            'current_index' => 'integer',
            'invalidated_at' => 'datetime',
            'negative_marking' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function attemptQuestions(): HasMany
    {
        return $this->hasMany(AttemptQuestion::class)->orderBy('position');
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'attempt_questions', 'attempt_id', 'question_id')
            ->withPivot(['id', 'position', 'option_order', 'selected_option_ids', 'numeric_answer', 'flagged', 'answered_at', 'is_correct', 'awarded_marks'])
            ->orderBy('attempt_questions.position');
    }

    public function isInProgress(): bool
    {
        return $this->status === 'in_progress';
    }

    public function isExpired(): bool
    {
        return $this->isInProgress() && $this->deadline_at !== null && now()->greaterThan($this->deadline_at);
    }
}
