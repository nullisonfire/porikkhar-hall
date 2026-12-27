<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttemptQuestion extends Model
{
    protected $fillable = ['attempt_id', 'question_id', 'position', 'option_order', 'selected_option_ids', 'numeric_answer', 'flagged', 'answered_at', 'is_correct', 'awarded_marks'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'option_order' => 'array',
            'selected_option_ids' => 'array',
            'numeric_answer' => 'decimal:4',
            'flagged' => 'boolean',
            'answered_at' => 'datetime',
            'is_correct' => 'boolean',
            'awarded_marks' => 'decimal:2',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ExamAttempt::class, 'attempt_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
