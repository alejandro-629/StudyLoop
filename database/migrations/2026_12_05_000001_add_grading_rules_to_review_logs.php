<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which answer-normalization rules graded the answer
        // (App\Support\Items\AnswerNormalizer::RULES_VERSION). Logs written
        // before this column existed were graded with rules version 1.
        Schema::table('review_logs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('grading_rules')->default(1)->after('grade');
        });
    }

    public function down(): void
    {
        Schema::table('review_logs', function (Blueprint $table): void {
            $table->dropColumn('grading_rules');
        });
    }
};
