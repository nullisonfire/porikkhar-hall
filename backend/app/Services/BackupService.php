<?php

namespace App\Services;

use App\Models\Backup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Database backups without daemons/root (shared cPanel):
 *  - SQLite: copy the database file into storage/app/backups.
 *  - MySQL/MariaDB: run mysqldump when the binary exists; the password
 *    travels via the MYSQL_PWD environment variable, never argv.
 *  - When R2 is configured the dump is also uploaded (presigned PUT)
 *    and storage_path becomes r2:<key>.
 *  - When no dump is possible the record is honestly `metadata_only`
 *    with the reason — never a fake "completed".
 * Retention (settings backups.retention_count) prunes old records/files.
 *
 * Encryption at rest: dumps are encrypted with Laravel Crypt (AES-256-CBC
 * + HMAC, keyed by APP_KEY) before hitting local disk or R2; the stored
 * file is `<name>.sql.enc`. The admin download endpoint decrypts local
 * backups on the fly. For an R2 ciphertext, restore by decrypting with
 * the same APP_KEY: `php artisan tinker` ->
 * file_put_contents('restore.sql', Crypt::decryptString(file_get_contents('backup.sql.enc')))
 * then import restore.sql. Losing APP_KEY loses the backups: escrow it.
 */
class BackupService
{
    public function __construct(private readonly SettingsService $settings) {}

    public function create(?int $createdBy = null): Backup
    {
        $driver = (string) DB::connection()->getDriverName();
        $filename = 'porikkhar-hall-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql.enc';
        $backup = Backup::create([
            'status' => 'pending',
            'driver' => $driver,
            'filename' => $filename,
            'created_by' => $createdBy,
        ]);

        try {
            $contents = $this->dump($driver, $note);
            if ($contents === null) {
                $backup->forceFill([
                    'status' => 'metadata_only',
                    'note' => $note ?? 'No dump method available on this host.',
                    'completed_at' => now(),
                ])->save();

                return $backup->refresh();
            }

            $plainChecksum = hash('sha256', $contents);
            $contents = \Illuminate\Support\Facades\Crypt::encryptString($contents);
            $relative = 'backups/'.$filename;
            Storage::disk('local')->put($relative, $contents);
            $storagePath = $relative;
            $uploadNote = null;

            $signer = R2Signer::fromEnv();
            if ($signer !== null) {
                try {
                    $key = 'backups/'.$filename;
                    $presigned = $signer->presignPut($key, 'application/sql', 900);
                    $response = Http::timeout(120)
                        ->withHeaders($presigned['headers'])
                        ->withBody($contents, 'application/sql')
                        ->put($presigned['url']);
                    if ($response->successful()) {
                        $storagePath = 'r2:'.$key;
                        Storage::disk('local')->delete($relative);
                    } else {
                        $uploadNote = 'R2 upload failed (HTTP '.$response->status().'); local copy kept.';
                    }
                } catch (Throwable $e) {
                    $uploadNote = 'R2 upload failed; local copy kept.';
                }
            }

            $backup->forceFill([
                'status' => 'completed',
                'storage_path' => $storagePath,
                'size_bytes' => strlen($contents),
                'checksum' => $plainChecksum,
                'note' => $uploadNote,
                'completed_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $backup->forceFill([
                'status' => 'failed',
                'note' => substr($e->getMessage(), 0, 1000),
                'completed_at' => now(),
            ])->save();
        }

        $this->prune();

        return $backup->refresh();
    }

    /** Decrypt a stored backup payload (APP_KEY must match creation time). */
    public static function decryptContents(string $ciphertext): string
    {
        return \Illuminate\Support\Facades\Crypt::decryptString($ciphertext);
    }

    private function dump(string $driver, ?string &$note = null): ?string
    {
        if ($driver === 'sqlite') {
            $path = (string) config('database.connections.sqlite.database');
            if ($path === ':memory:' || $path === '' || ! is_file($path)) {
                // In-memory / missing file: emit a schema+data SQL export so
                // the backup is still real and restorable.
                return $this->sqliteExport();
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                $note = 'SQLite database file could not be read.';

                return null;
            }

            return $contents;
        }

        if ($driver === 'mysql') {
            $binary = $this->findBinary('mysqldump') ?? $this->findBinary('mariadb-dump');
            if ($binary === null) {
                $note = 'mysqldump binary not available on this host; metadata only. Use cPanel backup or install client tools.';

                return null;
            }
            $config = config('database.connections.mysql');
            $args = [
                $binary,
                '--host='.(string) ($config['host'] ?? '127.0.0.1'),
                '--port='.(string) ($config['port'] ?? 3306),
                '--user='.(string) ($config['username'] ?? ''),
                '--single-transaction', '--quick', '--routines', '--triggers',
                (string) ($config['database'] ?? ''),
            ];
            $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
                'MYSQL_PWD' => (string) ($config['password'] ?? ''),
                'PATH' => (string) getenv('PATH'),
            ]);
            if (! is_resource($process)) {
                $note = 'Could not start mysqldump.';

                return null;
            }
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            if ($exit !== 0 || $stdout === false || $stdout === '') {
                $note = 'mysqldump failed: '.substr(trim((string) $stderr), 0, 500);

                return null;
            }

            return $stdout;
        }

        $note = "No backup driver for '{$driver}'.";

        return null;
    }

    /** Minimal SQL export for SQLite (schema + INSERTs), used for :memory:. */
    private function sqliteExport(): string
    {
        $out = "-- Porikkhar Hall SQLite export ".now()->toIso8601String()."\n";
        $tables = DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        foreach ($tables as $table) {
            $out .= $table->sql.";\n";
            foreach (DB::table($table->name)->get() as $row) {
                $values = array_map(function ($value): string {
                    if ($value === null) {
                        return 'NULL';
                    }
                    if (is_int($value) || is_float($value)) {
                        return (string) $value;
                    }

                    return "'".str_replace("'", "''", (string) $value)."'";
                }, array_values((array) $row));
                $out .= 'INSERT INTO "'.$table->name.'" VALUES ('.implode(',', $values).");\n";
            }
        }

        return $out;
    }

    private function findBinary(string $name): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/').'/'.$name;
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        foreach (['/usr/bin/', '/usr/local/bin/', '/bin/'] as $dir) {
            if (is_executable($dir.$name)) {
                return $dir.$name;
            }
        }

        return null;
    }

    public function prune(): void
    {
        $keep = max(1, $this->settings->int('backups.retention_count', 14));
        $old = Backup::query()->orderByDesc('id')->skip($keep)->take(1000)->get();
        foreach ($old as $backup) {
            if ($backup->storage_path && ! str_starts_with($backup->storage_path, 'r2:')) {
                try {
                    Storage::disk('local')->delete($backup->storage_path);
                } catch (Throwable) {
                }
            }
            $backup->delete();
        }
    }
}
