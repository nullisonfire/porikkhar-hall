<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            // single_choice|multiple_choice|true_false|numeric
            $table->string('type', 32)->default('single_choice')->index();
            $table->string('difficulty', 32)->default('medium')->index(); // easy|medium|hard
            $table->string('access_scope', 32)->default('free')->index(); // free|subscription
            $table->string('status', 32)->default('draft')->index(); // draft|active|archived
            $table->text('body_en');
            $table->text('body_bn')->nullable();
            $table->text('explanation_en')->nullable();
            $table->text('explanation_bn')->nullable();
            $table->decimal('marks', 8, 2)->default(1);
            $table->decimal('negative_marks', 8, 2)->default(0);
            $table->decimal('numeric_answer', 14, 4)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['subject_id', 'status', 'access_scope']);
            $table->index(['chapter_id', 'status']);
        });

        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->text('body_en');
            $table->text('body_bn')->nullable();
            $table->boolean('is_correct')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['question_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
    }
};
