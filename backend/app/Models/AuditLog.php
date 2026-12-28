<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    protected $fillable = ['user_id', 'action', 'subject_type', 'subject_id', 'meta', 'ip_address', 'user_agent', 'prev_hash', 'entry_hash'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): ?Model
    {
        $allowed = [
            \App\Models\User::class, \App\Models\Exam::class, \App\Models\Question::class,
            \App\Models\Payment::class, \App\Models\Voucher::class, \App\Models\Subscription::class,
            \App\Models\ExamAttempt::class, \App\Models\Policy::class, \App\Models\Backup::class,
        ];
        if (! $this->subject_type || ! $this->subject_id || ! in_array($this->subject_type, $allowed, true)) {
            return null;
        }

        return $this->subject_type::query()->find($this->subject_id);
    }
}
