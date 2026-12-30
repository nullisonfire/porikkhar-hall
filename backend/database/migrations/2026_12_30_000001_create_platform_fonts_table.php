<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Root-uploaded platform fonts (one active per language: bn / en).
 * The file itself lives on R2 (public URL) or the public disk; this
 * row carries the generated CSS family + stable URL the SPA applies
 * platform-wide via @font-face + --font-bn / --font-en.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_fonts', function (Blueprint $table) {
            $table->id();
            $table->string('language', 8); // bn | en
            $table->string('name', 190); // root-facing display name
            $table->string('family', 64)->unique(); // generated CSS family
            $table->string('format', 16); // woff2 | woff | ttf | otf
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('disk', 16); // r2 | public
            $table->string('storage_key', 512);
            $table->string('url', 1024);
            $table->boolean('is_active')->default(false);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['language', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_fonts');
    }
};
