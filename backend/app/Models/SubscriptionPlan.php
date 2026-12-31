<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class SubscriptionPlan extends Model
{
    protected $fillable = ['name_en', 'name_bn', 'slug', 'price', 'duration_days', 'level_id', 'scope_type', 'track_id', 'is_active', 'sort_order', 'promo_price', 'description_en', 'description_bn', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'duration_days' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /** Track scope (scope_type='track'): all of the track's levels, dynamically. */
    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }

    /** Levels scope (scope_type='levels'): exactly these levels. */
    public function levels(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Level::class, 'plan_levels', 'plan_id', 'level_id')->withTimestamps();
    }

    /** Last editor (W-2); economics editors live in plan_economics_editors. */
    public function lastEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Everyone who changed price/promo/duration/level — barred from ordering it. */
    public function economicsEditors(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'plan_economics_editors', 'plan_id', 'user_id')->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'plan_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'plan_id');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'plan_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
