<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // IANA zone used to decide which study day (04:00 boundary) a review
        // belongs to. Validated against DateTimeZone identifiers on write.
        Schema::table('users', function (Blueprint $table): void {
            $table->string('timezone', 64)->default('UTC')->after('email');
        });

        // Current scheduling state per learner, cohort and item. Always equal
        // to a fold of the matching review_logs (see ReviewLogReplayer);
        // `version` counts applied reviews and guards against two tabs.
        Schema::create('review_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cohort_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('algorithm', 16);
            $table->unsignedInteger('repetitions');
            $table->unsignedInteger('interval_days');
            $table->unsignedSmallInteger('ease_hundredths');
            $table->date('due_on')->nullable();
            $table->date('last_reviewed_on')->nullable();
            $table->unsignedInteger('review_count');
            $table->unsignedInteger('version');
            $table->timestamps();

            $table->unique(['user_id', 'cohort_id', 'item_id']);
            $table->index(['user_id', 'cohort_id', 'due_on']);
        });

        // Append-only answer history. One row per accepted answer; the
        // idempotency key makes retries return the first result, and the
        // unique state version lets only one of two racing tabs through.
        Schema::create('review_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cohort_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deck_version_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('item_version');
            $table->string('idempotency_key', 64);
            // The review_states.version the answer was given against.
            $table->unsignedInteger('state_version');
            // Canonical response as graded; request_sha256 covers deck
            // version, item, response and rating to spot reused keys.
            $table->json('response');
            $table->char('request_sha256', 64);
            $table->boolean('correct');
            $table->unsignedTinyInteger('grade');
            $table->string('algorithm', 16);
            $table->timestamp('answered_at');
            $table->string('timezone', 64);
            $table->date('study_day');
            // The due date this answer produced, so a replayed request can
            // return the original result even after later reviews.
            $table->date('due_on');
            $table->unsignedInteger('elapsed_ms')->nullable();

            $table->unique(['user_id', 'idempotency_key']);
            $table->unique(['user_id', 'cohort_id', 'item_id', 'state_version']);
            $table->index(['user_id', 'cohort_id', 'study_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_logs');
        Schema::dropIfExists('review_states');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });
    }
};
