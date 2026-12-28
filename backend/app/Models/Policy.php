<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Policy extends Model
{
    protected $fillable = ['kind', 'version', 'title_en', 'title_bn', 'body_en', 'body_bn', 'status', 'requires_acceptance', 'published_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'requires_acceptance' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
