<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One instructor request to draft items from one section. The job
        // that runs it may be retried; drafts are written once, together
        // with the run's completion.
        Schema::create('ai_draft_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('requested_types');
            $table->unsignedTinyInteger('requested_count');
            // The section hash when the run was requested; the job refuses
            // to draft from text that no longer matches it.
            $table->char('section_hash', 64);
            $table->string('status', 16);
            $table->string('failure_reason', 32)->nullable();
            $table->string('provider', 32);
            $table->string('model', 120)->nullable();
            $table->string('prompt_version', 40);
            $table->char('prompt_sha256', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('valid_count')->default(0);
            $table->unsignedSmallInteger('invalid_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['course_id', 'status']);
            $table->index(['source_section_id', 'status']);
        });

        // Proposed items, kept apart from `items` until an instructor
        // accepts one. `payload` is the model's proposal as received;
        // `problems` lists the validation rules an invalid one broke.
        Schema::create('ai_item_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('ai_draft_runs')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_section_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('type', 32)->nullable();
            $table->json('payload');
            $table->unsignedInteger('span_start')->nullable();
            $table->unsignedInteger('span_end')->nullable();
            $table->char('span_hash', 64)->nullable();
            $table->string('status', 16);
            $table->json('problems')->nullable();
            $table->string('model', 120)->nullable();
            $table->string('prompt_version', 40);
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('edited')->default(false);
            $table->string('reason_code', 32)->nullable();
            $table->string('reason_note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'position']);
            $table->index(['course_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_item_drafts');
        Schema::dropIfExists('ai_draft_runs');
    }
};
