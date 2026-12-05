<?php

declare(strict_types=1);

use App\Support\Reviews\ReviewLogReplayer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Replays every learner's review logs and compares them with the stored
// scheduling state. Exits 1 and lists the cards that differ.
Artisan::command('reviews:verify {--user= : Only this user id}', function (ReviewLogReplayer $replayer): int {
    $user = $this->option('user');
    $mismatches = $replayer->mismatches(is_numeric($user) ? (int) $user : null);

    foreach ($mismatches as $mismatch) {
        $this->error(sprintf(
            'user %d, cohort %d, item %d: stored %s, replayed %s',
            $mismatch['user_id'],
            $mismatch['cohort_id'],
            $mismatch['item_id'],
            json_encode($mismatch['stored']),
            json_encode($mismatch['replayed']),
        ));
    }

    if ($mismatches !== []) {
        return 1;
    }

    $this->info('Every stored review state matches its review logs.');

    return 0;
})->purpose('Check that stored review states equal a replay of the review logs');
