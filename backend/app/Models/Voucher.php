<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * code_hash only; see hashCode().
 */
class Voucher extends Model
{
    protected $fillable = ['code_hash', 'type', 'discount_type', 'discount_value', 'plan_id', 'level_id', 'max_redemptions', 'per_user_limit', 'redeemed_count', 'starts_at', 'expires_at', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'max_redemptions' => 'integer',
            'per_user_limit' => 'integer',
            'redeemed_count' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Hash a plaintext voucher code for storage/lookup. Plaintext is never stored. */
    public static function hashCode(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    public function isCurrentlyValid(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        if ($this->starts_at !== null && $this->starts_at->greaterThan(now())) {
            return false;
        }
        if ($this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now())) {
            return false;
        }
        if ($this->max_redemptions !== null && $this->redeemed_count >= $this->max_redemptions) {
            return false;
        }

        return true;
    }
}
