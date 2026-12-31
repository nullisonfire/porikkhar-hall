<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;

class Subscription extends Model
{
    protected $fillable = ['user_id', 'plan_id', 'level_id', 'scope_type', 'track_id', 'status', 'starts_at', 'expires_at', 'source', 'note', 'cancelled_reason'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }

    /** Levels scope (scope_type='levels'): exactly these levels. */
    public function levels(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Level::class, 'subscription_levels', 'subscription_id', 'level_id')->withTimestamps();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active')
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->status === 'active'
            && $this->starts_at !== null && $this->starts_at->lessThanOrEqualTo(now())
            && $this->expires_at !== null && $this->expires_at->greaterThan(now());
    }
}
