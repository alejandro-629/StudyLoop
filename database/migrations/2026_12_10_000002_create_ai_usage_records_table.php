<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per model call, written whether it answered or not.
        // Monthly token budgets add these up per organization, so rows
        // stay when the course or run they came from is deleted. No
        // course content, learner data or model output is stored here.
        Schema::create('ai_usage_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('ai_draft_runs')->nullOnDelete();
            $table->string('purpose', 32);
            $table->unsignedTinyInteger('attempt');
            // mock / hosted / local, and for the latter two the SDK provider.
            $table->string('provider', 32);
            $table->string('sdk_provider', 32)->nullable();
            $table->string('model', 120)->nullable();
            $table->string('prompt_version', 40);
            $table->char('prompt_sha256', 64);
            $table->string('outcome', 16);
            // Exception class only; messages may echo request content.
            $table->string('error_class', 160)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->boolean('tokens_estimated')->default(false);
            $table->unsignedInteger('latency_ms');
            $table->timestamp('created_at');

            $table->index(['organization_id', 'created_at']);
            $table->index('run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_records');
    }
};
