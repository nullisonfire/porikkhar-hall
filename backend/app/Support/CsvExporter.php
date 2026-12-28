<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streamed CSV with spreadsheet formula-injection guard: any cell whose
 * first character could start a formula (= + - @ tab CR) is prefixed
 * with a single quote, per OWASP CSV-injection guidance.
 */
class CsvExporter
{
    public static function escapeCell(mixed $value): string
    {
        $cell = $value === null ? '' : (string) $value;
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r", '|', '%'], true)) {
            $cell = "'".$cell;
        }

        return $cell;
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<mixed>>  $rows
     */
    public static function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Bangla text opens correctly in Excel.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn ($h) => self::escapeCell($h), $headers));
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($c) => self::escapeCell($c), $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
