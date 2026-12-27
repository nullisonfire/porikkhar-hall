<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * is_correct is intentionally not $hidden (admin/scoring need it);
 * student-facing serializers must omit it.
 */
class QuestionOption extends Model
{
    protected $fillable = ['question_id', 'body_en', 'body_bn', 'is_correct', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_correct' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
