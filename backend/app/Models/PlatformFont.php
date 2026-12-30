<?php

namespace App\Models;

use App\Support\FontScriptCheck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Root-uploaded platform font. At most one active row per language
 * (enforced transactionally on activate); no active row = the bundled
 * defaults (Hind Siliguri for bn, Inter for en).
 */
class PlatformFont extends Model
{
    public const LANGUAGES = ['bn', 'en'];

    public const DEFAULTS = [
        'bn' => ['family' => 'Hind Siliguri', 'name' => 'Hind Siliguri'],
        'en' => ['family' => 'Inter', 'name' => 'Inter'],
    ];

    public const CACHE_KEY = 'ph.fonts.v1';

    protected $fillable = [
        'language', 'name', 'family', 'format', 'mime_type', 'size_bytes',
        'disk', 'storage_key', 'url', 'is_active', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return array<string, mixed> */
    public function serialize(): array
    {
        return [
            'id' => (int) $this->id,
            'language' => $this->language,
            'name' => $this->name,
            'family' => $this->family,
            'format' => $this->format,
            'mime_type' => $this->mime_type,
            'size_bytes' => (int) $this->size_bytes,
            'disk' => $this->disk,
            'url' => $this->url,
            'is_active' => (bool) $this->is_active,
            // Legacy ANSI bn fonts can't render Unicode Bangla; the root
            // console warns (never blocks). Name-based here so existing
            // rows warn in the list; upload also checks the cmap.
            'legacy_ansi_warning' => FontScriptCheck::legacyAnsiWarning(
                (string) $this->language, (string) $this->name,
            ),
            'uploaded_by' => $this->uploaded_by !== null ? (int) $this->uploaded_by : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    public static function forgetCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
        }
    }

    /**
     * Public payload for /site: active font per language (or the bundled
     * default, url=null). Cached 60s; every write forgets the cache so a
     * root change reaches clients on the next /site poll.
     *
     * @return array{bn: array<string, mixed>, en: array<string, mixed>}
     */
    public static function publicPayload(): array
    {
        $defaults = [];
        foreach (self::LANGUAGES as $lang) {
            $defaults[$lang] = [
                'id' => null,
                'language' => $lang,
                'name' => self::DEFAULTS[$lang]['name'],
                'family' => self::DEFAULTS[$lang]['family'],
                'format' => null,
                'url' => null,
                'is_default' => true,
            ];
        }

        try {
            if (! Schema::hasTable('platform_fonts')) {
                return $defaults;
            }

            return Cache::remember(self::CACHE_KEY, 60, function () use ($defaults): array {
                $out = $defaults;
                foreach (self::query()->where('is_active', true)->get() as $font) {
                    if (! in_array($font->language, self::LANGUAGES, true)) {
                        continue;
                    }
                    $out[$font->language] = [
                        'id' => (int) $font->id,
                        'language' => $font->language,
                        'name' => $font->name,
                        'family' => $font->family,
                        'format' => $font->format,
                        'url' => $font->url,
                        'is_default' => false,
                    ];
                }

                return $out;
            });
        } catch (Throwable) {
            return $defaults;
        }
    }
}
