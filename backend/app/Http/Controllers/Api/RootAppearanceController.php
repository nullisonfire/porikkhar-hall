<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\PlatformFont;
use App\Services\R2Signer;
use App\Services\SettingsService;
use App\Support\AuditLogger;
use App\Support\ConfirmPassword;
use App\Support\FontScriptCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Root-only platform appearance: uploaded fonts (bn/en columns in the
 * root console) + snowfall overlay toggle. Admins cannot view or change
 * any of this — every endpoint re-checks role=root server-side, and the
 * generic settings endpoints reject appearance.* writes from non-root.
 *
 * Font upload safety: extension allowlist + size cap + magic-byte check
 * (the signature must match the claimed format) + mime allowlist, stored
 * under a random name with a generated CSS family. Nothing uploaded is
 * ever executed or included; it is served as a static font file only.
 * Storage: R2 when configured with a public URL (stable @font-face URL),
 * otherwise the public disk (/storage/fonts/...).
 */
class RootAppearanceController extends Controller
{
    use ControlPlaneHelpers;

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_PER_LANGUAGE = 20;

    /** format => [canonical mime, accepted magic prefixes] */
    private const FORMATS = [
        'woff2' => ['font/woff2', ['wOF2']],
        'woff' => ['font/woff', ['wOFF']],
        'ttf' => ['font/ttf', ["\x00\x01\x00\x00", 'true', 'ttcf']],
        'otf' => ['font/otf', ['OTTO']],
    ];

    /** Mimes finfo may report for real font files (magic bytes decide). */
    private const ACCEPTED_MIMES = [
        'font/woff2', 'font/woff', 'font/ttf', 'font/otf', 'font/sfnt',
        'application/font-woff2', 'application/font-woff',
        'application/x-font-woff2', 'application/x-font-woff',
        'application/x-font-ttf', 'application/x-font-otf',
        'application/x-font-truetype', 'application/x-font-opentype',
        'application/vnd.ms-opentype', 'application/font-sfnt',
        // .otf also maps to OpenDocument in some mime tables; the OTTO
        // magic-byte check above is what actually gates the file.
        'application/vnd.oasis.opendocument.formula-template',
        'application/octet-stream',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    private function assertRoot(Request $request): void
    {
        if (! $request->user()?->isRoot()) {
            throw new ApiException(
                'forbidden', 403,
                'Only root can manage platform appearance.',
                'শুধু রুট প্ল্যাটফর্মের চেহারা পরিচালনা করতে পারে।',
            );
        }
    }

    // ---- Fonts -----------------------------------------------------------

    /** GET /admin/root/fonts — both language columns + defaults. */
    public function fontsIndex(Request $request): JsonResponse
    {
        $this->assertRoot($request);
        $fonts = PlatformFont::query()
            ->orderBy('language')->orderByDesc('is_active')->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $fonts->map(fn (PlatformFont $f) => $f->serialize())->all(),
            'fonts' => [
                'bn' => $fonts->where('language', 'bn')->map(fn (PlatformFont $f) => $f->serialize())->values()->all(),
                'en' => $fonts->where('language', 'en')->map(fn (PlatformFont $f) => $f->serialize())->values()->all(),
            ],
            'defaults' => PlatformFont::publicPayload(),
            'max_bytes' => self::MAX_BYTES,
            'formats' => array_keys(self::FORMATS),
        ]);
    }

    /**
     * POST /admin/root/fonts (multipart: language, name?, font file,
     * current_password?) — step-up confirmed like other sensitive root
     * actions. The font starts inactive; root activates it explicitly.
     */
    public function fontsStore(Request $request): JsonResponse
    {
        $this->assertRoot($request);
        $v = $request->validate([
            'language' => ['required', Rule::in(PlatformFont::LANGUAGES)],
            'name' => ['nullable', 'string', 'max:120'],
            'font' => ['required', 'file', 'max:'.(int) (self::MAX_BYTES / 1024)],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        ConfirmPassword::assert($request);

        /** @var UploadedFile $file */
        $file = $request->file('font');
        $format = strtolower($file->getClientOriginalExtension());
        if (! isset(self::FORMATS[$format])) {
            throw ValidationException::withMessages([
                'font' => 'Only woff2, woff, ttf or otf font files are allowed.',
            ]);
        }
        if ((int) $file->getSize() > self::MAX_BYTES || (int) $file->getSize() < 16) {
            throw ValidationException::withMessages([
                'font' => 'Font file must be between 16 bytes and 5 MB.',
            ]);
        }
        $contents = (string) file_get_contents($file->getRealPath());
        [$mime, $magics] = self::FORMATS[$format];
        $magicOk = false;
        foreach ($magics as $magic) {
            if (str_starts_with($contents, $magic)) {
                $magicOk = true;
                break;
            }
        }
        if (! $magicOk) {
            throw ValidationException::withMessages([
                'font' => 'This file is not a valid '.$format.' font (signature mismatch).',
            ]);
        }
        $detected = strtolower((string) ($file->getMimeType() ?? ''));
        if ($detected !== '' && ! in_array($detected, self::ACCEPTED_MIMES, true)) {
            throw ValidationException::withMessages([
                'font' => 'This file type is not allowed as a font.',
            ]);
        }
        if (PlatformFont::query()->where('language', $v['language'])->count() >= self::MAX_PER_LANGUAGE) {
            throw new ApiException(
                'font_limit_reached', 422,
                'Too many fonts for this language. Delete an inactive font first.',
                'এই ভাষায় অনেক ফন্ট আছে। আগে একটি নিষ্ক্রিয় ফন্ট মুছুন।',
            );
        }

        $uuid = (string) Str::uuid();
        $key = 'fonts/'.$v['language'].'/'.$uuid.'.'.$format;
        [$disk, $url] = $this->storeFont($key, $contents, $mime);

        $name = trim((string) ($v['name'] ?? ''));
        if ($name === '') {
            $name = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
            $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'Font', 0, 120);
        }

        try {
            $font = PlatformFont::create([
                'language' => $v['language'],
                'name' => $name,
                // Generated family: uploaded names never reach CSS, so no
                // CSS injection through a crafted font/file name.
                'family' => 'PHF-'.substr(str_replace('-', '', $uuid), 0, 12),
                'format' => $format,
                'mime_type' => $mime,
                'size_bytes' => strlen($contents),
                'disk' => $disk,
                'storage_key' => $key,
                'url' => $url,
                'is_active' => false,
                'uploaded_by' => $request->user()->id,
            ]);
        } catch (Throwable $e) {
            $this->deleteObject($disk, $key);
            throw $e;
        }

        // Legacy ANSI guard (bn only, warning never blocks): name
        // heuristic + cmap Bengali-block check when parseable.
        $legacyAnsi = FontScriptCheck::legacyAnsiWarning(
            $font->language,
            $name.' '.pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            $contents,
            $format,
        );

        AuditLogger::log($request, 'platform_font.uploaded', PlatformFont::class, $font->id, [
            'language' => $font->language, 'format' => $format,
            'size_bytes' => $font->size_bytes, 'disk' => $disk,
            'legacy_ansi_warning' => $legacyAnsi,
        ]);

        return $this->ok('Font uploaded.', 'ফন্ট আপলোড হয়েছে।', [
            'font' => array_merge($font->serialize(), [
                'legacy_ansi_warning' => $legacyAnsi,
            ]),
        ], 201);
    }

    /** POST /admin/root/fonts/{id}/activate — one active per language. */
    public function fontsActivate(Request $request, int $id): JsonResponse
    {
        $this->assertRoot($request);
        $font = PlatformFont::query()->find($id)
            ?? $this->notFound('Font not found.', 'ফন্টটি পাওয়া যায়নি।');

        DB::transaction(function () use ($font): void {
            PlatformFont::query()->where('language', $font->language)
                ->whereKeyNot($font->id)->update(['is_active' => false]);
            $font->forceFill(['is_active' => true])->save();
        });
        PlatformFont::forgetCache();
        AuditLogger::log($request, 'platform_font.activated', PlatformFont::class, $font->id, [
            'language' => $font->language,
        ]);

        return $this->ok('Font activated.', 'ফন্ট সক্রিয় করা হয়েছে।', [
            'font' => $font->refresh()->serialize(),
            'fonts' => PlatformFont::publicPayload(),
        ]);
    }

    /** POST /admin/root/fonts/{id}/deactivate — back to bundled default. */
    public function fontsDeactivate(Request $request, int $id): JsonResponse
    {
        $this->assertRoot($request);
        $font = PlatformFont::query()->find($id)
            ?? $this->notFound('Font not found.', 'ফন্টটি পাওয়া যায়নি।');
        $font->forceFill(['is_active' => false])->save();
        PlatformFont::forgetCache();
        AuditLogger::log($request, 'platform_font.deactivated', PlatformFont::class, $font->id, [
            'language' => $font->language,
        ]);

        return $this->ok('Default font restored.', 'ডিফল্ট ফন্ট ফিরিয়ে আনা হয়েছে।', [
            'font' => $font->refresh()->serialize(),
            'fonts' => PlatformFont::publicPayload(),
        ]);
    }

    /**
     * DELETE /admin/root/fonts/{id} — inactive fonts only; the active
     * font is protected (deactivate or activate another first).
     * Step-up confirmed.
     */
    public function fontsDestroy(Request $request, int $id): JsonResponse
    {
        $this->assertRoot($request);
        $request->validate([
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        ConfirmPassword::assert($request);
        $font = PlatformFont::query()->find($id)
            ?? $this->notFound('Font not found.', 'ফন্টটি পাওয়া যায়নি।');
        if ($font->is_active) {
            throw new ApiException(
                'font_active', 422,
                'The active font cannot be deleted. Activate another font or restore the default first.',
                'সক্রিয় ফন্ট মোছা যাবে না। আগে অন্য ফন্ট সক্রিয় করুন বা ডিফল্ট ফিরিয়ে আনুন।',
            );
        }
        $disk = $font->disk;
        $key = $font->storage_key;
        $font->delete();
        $this->deleteObject($disk, $key);
        PlatformFont::forgetCache();
        AuditLogger::log($request, 'platform_font.deleted', PlatformFont::class, $id, [
            'language' => $font->language,
        ]);

        return $this->ok('Font deleted.', 'ফন্ট মোছা হয়েছে।', ['deleted' => true]);
    }

    /**
     * Store font bytes: R2 (only with a public URL, so @font-face gets a
     * stable cacheable address) else the public disk. An R2 failure
     * falls back to the public disk rather than losing the upload; the
     * recorded disk says where the file actually lives.
     *
     * @return array{0: string, 1: string} [disk, url]
     */
    private function storeFont(string $key, string $contents, string $mime): array
    {
        $publicUrl = trim((string) config('services.r2.public_url', ''));
        $signer = $publicUrl !== '' ? R2Signer::fromEnv() : null;
        if ($signer !== null) {
            try {
                $presigned = $signer->presignPut($key, $mime, 300, null, strlen($contents));
                $response = Http::withHeaders($presigned['headers'])
                    ->withBody($contents, $mime)
                    ->timeout(30)
                    ->put($presigned['url']);
                if ($response->successful()) {
                    $encoded = implode('/', array_map('rawurlencode', explode('/', $key)));

                    return ['r2', rtrim($publicUrl, '/').'/'.$encoded];
                }
            } catch (Throwable) {
                // fall through to public disk
            }
        }

        Storage::disk('public')->put($key, $contents);

        return ['public', '/storage/'.$key];
    }

    private function deleteObject(string $disk, string $key): void
    {
        try {
            if ($disk === 'r2') {
                $signer = R2Signer::fromEnv();
                if ($signer !== null) {
                    $signed = $signer->signedDelete($key);
                    Http::withHeaders($signed['headers'])->timeout(15)->delete($signed['url']);
                }
            } else {
                Storage::disk('public')->delete($key);
            }
        } catch (Throwable) {
            // Row is already gone; an orphaned static file is harmless.
        }
    }

    // ---- Snowfall ----------------------------------------------------------

    /** GET /admin/root/appearance — snowfall state for the root console. */
    public function appearanceShow(Request $request): JsonResponse
    {
        $this->assertRoot($request);

        return response()->json(['appearance' => $this->appearancePayload()]);
    }

    /** PUT /admin/root/appearance {snowfall_enabled, snowfall_density?} */
    public function appearanceUpdate(Request $request): JsonResponse
    {
        $this->assertRoot($request);
        $v = $request->validate([
            'snowfall_enabled' => ['required', 'boolean'],
            'snowfall_density' => ['sometimes', Rule::in(['light', 'medium'])],
        ]);
        $updates = ['appearance.snowfall_enabled' => (bool) $v['snowfall_enabled']];
        if (isset($v['snowfall_density'])) {
            $updates['appearance.snowfall_density'] = $v['snowfall_density'];
        }
        $this->settings->setMany($updates);
        AuditLogger::log($request, 'appearance.updated', null, null, $updates);

        return $this->ok('Appearance updated.', 'চেহারা হালনাগাদ হয়েছে।', [
            'appearance' => $this->appearancePayload(),
        ]);
    }

    /** @return array{snowfall_enabled: bool, snowfall_density: string} */
    private function appearancePayload(): array
    {
        return [
            'snowfall_enabled' => $this->settings->bool('appearance.snowfall_enabled'),
            'snowfall_density' => (string) $this->settings->get('appearance.snowfall_density', 'light'),
        ];
    }
}
