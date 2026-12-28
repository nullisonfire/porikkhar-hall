<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Roles: student|admin|root. Statuses: active|suspended|banned.
 * password is nullable for Google-only accounts.
 *
 * NOTE: Notifiable is intentionally not used — `notifications` is our own
 * app-level table (App\Models\Notification), incompatible with Laravel's
 * database-notification channel. Mail notifications (password reset)
 * still work via CanResetPassword.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'email', 'password', 'role', 'status', 'locale', 'phone',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'restricted_until' => 'datetime',
            'email_preferences' => 'array',
            'password' => 'hashed',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin' || $this->role === 'root';
    }

    public function isRoot(): bool
    {
        return $this->role === 'root';
    }

    /** Root can do everything; anyone else needs an explicit grant row. */
    public function hasPermission(string $key): bool
    {
        if ($this->isRoot()) {
            return true;
        }
        // Grants only count for admin role: a demoted admin (or a student
        // who somehow holds grant rows) has no admin powers (S-04).
        if ($this->role !== 'admin') {
            return false;
        }

        if ($this->relationLoaded('permissions')) {
            return $this->permissions->contains('key', $key);
        }

        return $this->permissions()->where('permissions.key', $key)->exists();
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'admin_permission_grants')->withTimestamps();
    }

    public function permissionGrants(): HasMany
    {
        return $this->hasMany(AdminPermissionGrant::class);
    }

    public function policyAcceptances(): HasMany
    {
        return $this->hasMany(PolicyAcceptance::class);
    }

    public function oauthAccounts(): HasMany
    {
        return $this->hasMany(OauthAccount::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Subscription currently granting access, optionally for one level.
     * level_id = null covers every level; a level-specific subscription
     * is preferred when both exist. No argument: any active one counts.
     */
    public function activeSubscriptionFor(?int $levelId = null): ?Subscription
    {
        return $this->subscriptions()
            ->active()
            ->when($levelId !== null, function ($query) use ($levelId) {
                $query->where(function ($q) use ($levelId) {
                    $q->whereNull('level_id')->orWhere('level_id', $levelId);
                });
            })
            ->orderByRaw('CASE WHEN level_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('expires_at')
            ->first();
    }

    public function hasActiveSubscription(?int $levelId = null): bool
    {
        return $this->activeSubscriptionFor($levelId) !== null;
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function favourites(): HasMany
    {
        return $this->hasMany(Favourite::class);
    }

    public function questionReports(): HasMany
    {
        return $this->hasMany(QuestionReport::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function reviewedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'reviewed_by');
    }

    public function voucherRedemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class)->orderByDesc('created_at');
    }

    public function supportConversations(): HasMany
    {
        return $this->hasMany(SupportConversation::class);
    }

    public function assignedSupportConversations(): HasMany
    {
        return $this->hasMany(SupportConversation::class, 'assigned_to');
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'sender_id');
    }

    public function avatarAttachment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'avatar_attachment_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function createdQuestions(): HasMany
    {
        return $this->hasMany(Question::class, 'created_by');
    }

    public function createdExams(): HasMany
    {
        return $this->hasMany(Exam::class, 'created_by');
    }

    public function createdVouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'created_by');
    }
}
