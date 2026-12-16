<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FSRS memory state in whole millionths (stability in days,
        // difficulty 1–10). Null for SM-2 cards and cards not reviewed yet.
        Schema::table('review_states', function (Blueprint $table): void {
            $table->unsignedBigInteger('stability_microdays')->nullable()->after('ease_hundredths');
            $table->unsignedInteger('difficulty_millionths')->nullable()->after('stability_microdays');
        });
    }

    public function down(): void
    {
        Schema::table('review_states', function (Blueprint $table): void {
            $table->dropColumn(['stability_microdays', 'difficulty_millionths']);
        });
    }
};
