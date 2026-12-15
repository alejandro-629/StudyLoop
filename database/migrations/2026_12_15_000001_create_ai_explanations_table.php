<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One "Why?" explanation per item version and prompt version,
        // shared by every learner who asks. It is written from the item's
        // linked span only and must quote that span verbatim; the quote's
        // offsets (code points in the material version's normalized text)
        // are computed here, never taken from the model. No learner data
        // is stored or sent.
        Schema::create('ai_explanations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('item_version');
            // The published snapshot the explanation was first asked for;
            // the job reads the question and the span from it.
            $table->foreignId('deck_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_section_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('span_start')->nullable();
            $table->unsignedInteger('span_end')->nullable();
            $table->char('span_hash', 64)->nullable();
            $table->string('status', 16);
            $table->string('failure_reason', 32)->nullable();
            // Rule codes an unusable answer broke; never its text.
            $table->json('problems')->nullable();
            $table->text('explanation')->nullable();
            $table->text('quote')->nullable();
            $table->unsignedInteger('quote_start')->nullable();
            $table->unsignedInteger('quote_end')->nullable();
            $table->string('provider', 32);
            $table->string('model', 120)->nullable();
            $table->string('prompt_version', 40);
            $table->char('prompt_sha256', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['item_id', 'item_version', 'prompt_version']);
            $table->index(['course_id', 'status']);
        });

        Schema::table('ai_usage_records', function (Blueprint $table): void {
            $table->foreignId('explanation_id')->nullable()->after('run_id')->constrained('ai_explanations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_records', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('explanation_id');
        });

        Schema::dropIfExists('ai_explanations');
    }
};
