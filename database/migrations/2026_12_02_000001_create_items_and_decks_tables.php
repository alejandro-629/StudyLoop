<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->text('prompt');
            $table->json('choices')->nullable();
            $table->json('answer');
            // The cited passage: code-point offsets into the section's
            // material version text (start inclusive, end exclusive) and
            // the SHA-256 of exactly that range when the item was saved.
            $table->foreignId('source_section_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('span_start')->nullable();
            $table->unsignedInteger('span_end')->nullable();
            $table->char('span_hash', 64)->nullable();
            $table->string('status', 16);
            $table->string('origin', 16);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['course_id', 'status']);
            $table->index(['course_id', 'type']);
        });

        Schema::create('decks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cohort_id')->constrained()->cascadeOnDelete();
            // Denormalized so item membership can be checked against the
            // course without joining through the cohort.
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['cohort_id', 'title']);
        });

        // The working set an instructor edits; learners never read it.
        Schema::create('deck_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deck_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');

            $table->unique(['deck_id', 'item_id']);
            $table->unique(['deck_id', 'position']);
        });

        // Published snapshots. Rows are written once and never updated:
        // `items` holds each item's content as it was at publish time.
        Schema::create('deck_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deck_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('items');
            $table->unsignedInteger('item_count');
            $table->char('content_sha256', 64);
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at');

            $table->unique(['deck_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deck_versions');
        Schema::dropIfExists('deck_items');
        Schema::dropIfExists('decks');
        Schema::dropIfExists('items');
    }
};
