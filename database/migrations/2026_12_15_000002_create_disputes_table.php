<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A learner's objection to one card as they were shown it (the
        // item version in a published deck version of their cohort). One
        // per learner and item version; decided once by a TA, instructor
        // or org admin, with an outcome code and a note.
        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cohort_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('item_version');
            $table->foreignId('deck_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The learner's latest answer to that card when they disputed it.
            $table->foreignId('review_log_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 32);
            $table->text('note')->nullable();
            $table->string('status', 16);
            $table->string('resolution', 32)->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'cohort_id', 'item_id', 'item_version']);
            $table->index(['cohort_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
    }
};
