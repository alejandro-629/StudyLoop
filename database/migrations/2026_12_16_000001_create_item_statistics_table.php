<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nightly item statistics per cohort and item version, rebuilt from
        // review_logs answered before `computed_through` (see
        // App\Support\Analytics\ItemStatisticsRollup). Counts are always
        // kept so the rollup can be reconciled with the logs; the derived
        // figures are null when the group is too small to show or the
        // statistic is undefined (`discrimination_note` says why).
        Schema::create('item_statistics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cohort_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('item_version');
            // Learners with a first answer to this item version, and how
            // many of those first answers were correct.
            $table->unsignedInteger('learners');
            $table->unsignedInteger('first_correct');
            // Every answer to this item version (retries included).
            $table->unsignedInteger('reviews');
            $table->unsignedInteger('reviews_correct');
            $table->boolean('suppressed');
            // Share correct on the first try, in thousandths (p-value).
            $table->unsignedSmallInteger('difficulty_permille')->nullable();
            // Corrected point-biserial correlation, in thousandths (−1000…1000).
            $table->smallInteger('discrimination_milli')->nullable();
            $table->unsignedInteger('discrimination_learners');
            $table->string('discrimination_note', 32)->nullable();
            $table->unsignedSmallInteger('rules_version');
            $table->timestamp('computed_through');
            $table->timestamp('computed_at');

            $table->unique(['cohort_id', 'item_id', 'item_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_statistics');
    }
};
