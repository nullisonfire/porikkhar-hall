<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Permission;
use App\Models\User;
use Throwable;

/**
 * Public shape of a user. Never includes password / remember_token.
 * Admins and root additionally get their effective permission keys.
 */
class UserSerializer
{
    /** @return array<string, mixed> */
    public static function make(User $user): array
    {
        $data = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ?? 'student',
            'status' => $user->status ?? 'active',
            'locale' => $user->locale ?? 'bn',
            'phone' => $user->phone ?? null,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'avatar_attachment_id' => $user->avatar_attachment_id !== null ? (int) $user->avatar_attachment_id : null,
            'avatar_url' => self::avatarUrl($user),
            'email_preferences' => $user->email_preferences ?? new \stdClass,
        ];

        if (in_array($data['role'], ['admin', 'root'], true)) {
            $data['permissions'] = self::permissions($user);
        }

        return $data;
    }

    private static function avatarUrl(User $user): ?string
    {
        if (empty($user->avatar_attachment_id)) return null;
        $att = $user->relationLoaded('avatarAttachment')
            ? $user->avatarAttachment
            : Attachment::query()->whereKey($user->avatar_attachment_id)
                ->where('user_id', $user->id)->where('purpose', 'avatar')
                ->where('status', 'verified')->first();
        if ($att === null || (int) $att->user_id !== (int) $user->id) return null;
        return $att->displayUrl();
    }

    /** @return list<string> */
    private static function permissions(User $user): array
    {
        try {
            if (class_exists(Permission::class)) {
                $keys = Permission::query()->pluck('key')->filter()->values()->all();
                if ($keys !== []) {
                    if (($user->role ?? null) === 'root') {
                        return array_values($keys);
                    }
                    if (method_exists($user, 'hasPermission')) {
                        return array_values(array_filter(
                            $keys,
                            fn ($key) => $user->hasPermission((string) $key),
                        ));
                    }
                }
            }
        } catch (Throwable) {
            // Permissions table/model not ready yet: fall through.
        }

        return ($user->role ?? null) === 'root' ? ['*'] : [];
    }
}
