<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Services\R2Signer;

class Attachment extends Model
{
    protected $fillable = ['user_id', 'purpose', 'r2_key', 'content_type', 'size_bytes', 'status', 'original_name', 'used_at', 'linked_to', 'etag'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    /**
     * Atomically claim this attachment for exactly one link (V-7):
     * verified, expected purpose, owned by $userId (null = any owner,
     * staff flows), and unused — or already linked to $linkedTo
     * (idempotent re-save of the same link). Returns true on claim.
     * Must run inside the caller's transaction so a later failure
     * rolls the claim back.
     */
    public static function claim(int $id, ?int $userId, string $purpose, string $linkedTo): bool
    {
        $updated = static::query()
            ->whereKey($id)
            ->where('purpose', $purpose)
            ->where('status', 'verified')
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->where(fn ($q) => $q->whereNull('used_at')->orWhere('linked_to', $linkedTo))
            ->update(['used_at' => now(), 'linked_to' => $linkedTo]);

        return $updated > 0;
    }

    /**
     * Display URL — AVATAR PURPOSE ONLY. Avatars are public-by-design
     * profile pictures: when R2_PUBLIC_URL is set (public bucket/custom
     * domain) the stable public URL is returned; otherwise a 1-hour
     * signed GET against the private bucket. Every other purpose
     * (payment_receipt, support, ...) NEVER gets a URL here — those go
     * through the permission-scoped download-url endpoint only.
     * Unverified attachments have no URL.
     */
    public function displayUrl(): ?string
    {
        if ($this->purpose !== 'avatar' || $this->status !== 'verified' || empty($this->r2_key)) {
            return null;
        }
        $public = trim((string) config('services.r2.public_url', ''));
        if ($public !== '') {
            $key = implode('/', array_map('rawurlencode', explode('/', ltrim((string) $this->r2_key, '/'))));
            return rtrim($public, '/').'/'.$key;
        }
        $signer = R2Signer::fromEnv();
        return $signer?->presignGet((string) $this->r2_key, 3600);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supportMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class);
    }
}
