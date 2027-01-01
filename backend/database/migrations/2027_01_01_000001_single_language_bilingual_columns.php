<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single-language content is first-class: a Bangla-only question
 * (body_en = '') or an English-only ICAB question (body_bn = '')
 * must never 500. Laravel's ConvertEmptyStringsToNull turned the
 * blank side into null and the NOT NULL *_en columns rejected the
 * insert (PDO 1048 on questions.body_en during a 44-question
 * Bangla-only JSON import).
 *
 * Application code now normalizes blank bilingual text to '' before
 * writing; this migration also makes every bilingual *_en column
 * nullable so no present or future write path (editor, JSON import,
 * AI import, seeders) can crash on a blank language again. The UI
 * already falls back to whichever language is filled.
 */
return new class extends Migration
{
    /** table => [column => blueprint type] for NOT NULL *_en columns. */
    private const COLUMNS = [
        'permissions' => ['name_en' => 'string'],
        'tracks' => ['name_en' => 'string'],
        'levels' => ['name_en' => 'string'],
        'subjects' => ['name_en' => 'string'],
        'chapters' => ['name_en' => 'string'],
        'questions' => ['body_en' => 'text'],
        'question_options' => ['body_en' => 'text'],
        'exams' => ['title_en' => 'string'],
        'subscription_plans' => ['name_en' => 'string'],
        'announcements' => ['title_en' => 'string', 'body_en' => 'text'],
        'payment_accounts' => ['name_en' => 'string'],
        'policies' => ['title_en' => 'string', 'body_en' => 'longText'],
        'email_templates' => [
            'name_en' => 'string', 'subject_en' => 'string', 'body_en' => 'longText',
        ],
        'feature_flags' => ['name_en' => 'string'],
        'canned_replies' => ['body_en' => 'text'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column => $type) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $t) use ($column, $type) {
                    $t->{$type}($column)->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column => $type) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                DB::table($table)->whereNull($column)->update([$column => '']);
                Schema::table($table, function (Blueprint $t) use ($column, $type) {
                    $t->{$type}($column)->nullable(false)->change();
                });
            }
        }
    }
};
