<?php

namespace App\Support;

/**
 * Legacy ANSI Bangla font guard for root platform-font uploads.
 *
 * ANSI fonts (e.g. "kalpurush ANSI") map Bangla glyphs onto Latin
 * codepoints, so they can never render Unicode Bangla — activating one
 * in the bn slot silently falls back. Detection is warning-only and
 * bn-only: name heuristic, plus (when parseable) a cmap check for the
 * Bengali block U+0980–U+09FF. English fonts are never flagged.
 *
 * cmap parsing covers sfnt (ttf/otf/ttcf) and woff (zlib tables);
 * woff2 needs brotli, which shared hosting may lack, so it returns
 * null (unknown) and the name heuristic decides.
 */
final class FontScriptCheck
{
    private const BENGALI_MIN = 0x0980;

    private const BENGALI_MAX = 0x09FF;

    public static function nameLooksLegacyAnsi(string $name): bool
    {
        return preg_match('/ansi(\b|$)/i', trim($name)) === 1;
    }

    /**
     * True when a bn font looks legacy-ANSI: ANSI in the display/file
     * name, or a parseable cmap with no Bengali-block mapping.
     */
    public static function legacyAnsiWarning(
        string $language,
        string $name,
        ?string $contents = null,
        ?string $format = null,
    ): bool {
        if ($language !== 'bn') {
            return false;
        }
        if (self::nameLooksLegacyAnsi($name)) {
            return true;
        }
        if ($contents === null || $format === null) {
            return false;
        }

        return self::hasBengaliCmap($contents, $format) === false;
    }

    /**
     * Whether the font cmap maps any Bengali-block codepoint to a real
     * glyph: true/false when parseable, null when not (woff2, corrupt).
     */
    public static function hasBengaliCmap(string $contents, string $format): ?bool
    {
        $cmap = match (strtolower($format)) {
            'ttf', 'otf' => self::sfntTable($contents, 'cmap'),
            'woff' => self::woffTable($contents, 'cmap'),
            default => null,
        };
        if ($cmap === null || strlen($cmap) < 4) {
            return null;
        }

        $numTables = self::u16($cmap, 2);
        if ($numTables === null || $numTables > 64) {
            return null;
        }
        $parseable = false;
        for ($i = 0; $i < $numTables; $i++) {
            $offset = self::u32($cmap, 4 + $i * 8 + 4);
            if ($offset === null || $offset + 2 > strlen($cmap)) {
                continue;
            }
            $result = match (self::u16($cmap, $offset)) {
                4 => self::cmapFormat4($cmap, $offset),
                6 => self::cmapFormat6($cmap, $offset),
                12 => self::cmapFormat12($cmap, $offset),
                default => null,
            };
            if ($result === true) {
                return true;
            }
            $parseable = $parseable || $result === false;
        }

        return $parseable ? false : null;
    }

    /** Raw table bytes from an sfnt (ttf/otf, ttcf = first font). */
    private static function sfntTable(string $contents, string $tag): ?string
    {
        $base = 0;
        if (str_starts_with($contents, 'ttcf')) {
            $base = self::u32($contents, 12);
            if ($base === null) {
                return null;
            }
        }
        $numTables = self::u16($contents, $base + 4);
        if ($numTables === null || $numTables > 128) {
            return null;
        }
        for ($i = 0; $i < $numTables; $i++) {
            $rec = $base + 12 + $i * 16;
            if (substr($contents, $rec, 4) !== $tag) {
                continue;
            }
            $offset = self::u32($contents, $rec + 8);
            $length = self::u32($contents, $rec + 12);
            if ($offset === null || $length === null
                || $offset + $length > strlen($contents)) {
                return null;
            }

            return substr($contents, $offset, $length);
        }

        return null;
    }

    /** Raw table bytes from a woff (zlib-compressed table directory). */
    private static function woffTable(string $contents, string $tag): ?string
    {
        if (! str_starts_with($contents, 'wOFF')) {
            return null;
        }
        $numTables = self::u16($contents, 12);
        if ($numTables === null || $numTables > 128) {
            return null;
        }
        for ($i = 0; $i < $numTables; $i++) {
            $rec = 44 + $i * 20;
            if (substr($contents, $rec, 4) !== $tag) {
                continue;
            }
            $offset = self::u32($contents, $rec + 4);
            $compLength = self::u32($contents, $rec + 8);
            $origLength = self::u32($contents, $rec + 12);
            if ($offset === null || $compLength === null || $origLength === null
                || $offset + $compLength > strlen($contents)
                || $origLength > 16 * 1024 * 1024) {
                return null;
            }
            $raw = substr($contents, $offset, $compLength);
            if ($compLength === $origLength) {
                return $raw;
            }
            $inflated = @gzuncompress($raw);

            return $inflated === false ? null : $inflated;
        }

        return null;
    }

    private static function cmapFormat12(string $cmap, int $off): ?bool
    {
        $nGroups = self::u32($cmap, $off + 12);
        if ($nGroups === null || $nGroups > 100000
            || $off + 16 + $nGroups * 12 > strlen($cmap)) {
            return null;
        }
        for ($i = 0; $i < $nGroups; $i++) {
            $g = $off + 16 + $i * 12;
            $start = self::u32($cmap, $g);
            $end = self::u32($cmap, $g + 4);
            $glyph = self::u32($cmap, $g + 8);
            if ($start === null || $end === null || $glyph === null) {
                return null;
            }
            $lo = max($start, self::BENGALI_MIN);
            $hi = min($end, self::BENGALI_MAX);
            // Glyph 0 is .notdef; any other codepoint in the overlap maps.
            if ($lo <= $hi && ($hi > $lo || $glyph + ($lo - $start) !== 0)) {
                return true;
            }
        }

        return false;
    }

    private static function cmapFormat4(string $cmap, int $off): ?bool
    {
        $length = self::u16($cmap, $off + 2);
        $segCountX2 = self::u16($cmap, $off + 6);
        if ($length === null || $segCountX2 === null || $segCountX2 % 2 !== 0
            || $off + $length > strlen($cmap)) {
            return null;
        }
        $segCount = intdiv($segCountX2, 2);
        $endCodes = $off + 14;
        $startCodes = $endCodes + $segCountX2 + 2;
        $idDeltas = $startCodes + $segCountX2;
        $idRangeOffsets = $idDeltas + $segCountX2;
        if ($idRangeOffsets + $segCountX2 > $off + $length) {
            return null;
        }
        for ($i = 0; $i < $segCount; $i++) {
            $end = self::u16($cmap, $endCodes + $i * 2);
            $start = self::u16($cmap, $startCodes + $i * 2);
            if ($end === null || $start === null) {
                return null;
            }
            $lo = max($start, self::BENGALI_MIN);
            $hi = min($end, self::BENGALI_MAX);
            if ($lo > $hi) {
                continue;
            }
            $rangeOffsetAt = $idRangeOffsets + $i * 2;
            $rangeOffset = self::u16($cmap, $rangeOffsetAt);
            if ($rangeOffset === null) {
                return null;
            }
            if ($rangeOffset === 0) {
                $delta = self::i16($cmap, $idDeltas + $i * 2);
                if ($delta === null) {
                    return null;
                }
                // (code + delta) mod 65536 is 0 for at most one code.
                if ($hi > $lo || (($lo + $delta) & 0xFFFF) !== 0) {
                    return true;
                }
                continue;
            }
            for ($code = $lo; $code <= $hi; $code++) {
                $glyphAt = $rangeOffsetAt + $rangeOffset + ($code - $start) * 2;
                $glyph = self::u16($cmap, $glyphAt);
                if ($glyph === null) {
                    return null;
                }
                if ($glyph !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function cmapFormat6(string $cmap, int $off): ?bool
    {
        $first = self::u16($cmap, $off + 6);
        $count = self::u16($cmap, $off + 8);
        if ($first === null || $count === null
            || $off + 10 + $count * 2 > strlen($cmap)) {
            return null;
        }
        $lo = max($first, self::BENGALI_MIN);
        $hi = min($first + $count - 1, self::BENGALI_MAX);
        for ($code = $lo; $code <= $hi; $code++) {
            if (self::u16($cmap, $off + 10 + ($code - $first) * 2) !== 0) {
                return true;
            }
        }

        return false;
    }

    private static function u16(string $bytes, int $offset): ?int
    {
        if ($offset < 0 || $offset + 2 > strlen($bytes)) {
            return null;
        }

        return unpack('n', substr($bytes, $offset, 2))[1];
    }

    private static function i16(string $bytes, int $offset): ?int
    {
        $value = self::u16($bytes, $offset);

        return $value === null ? null : ($value >= 0x8000 ? $value - 0x10000 : $value);
    }

    private static function u32(string $bytes, int $offset): ?int
    {
        if ($offset < 0 || $offset + 4 > strlen($bytes)) {
            return null;
        }

        return unpack('N', substr($bytes, $offset, 4))[1];
    }
}
