<?php

declare(strict_types=1);

use App\Support\Deployment\DeploymentCheck;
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

// Runs before migrations on every staging/production deploy. Lists refused
// settings by code and config key (never their values); exits 1 when there
// are any in staging/production or with --strict, otherwise only warns.
Artisan::command('deploy:check {--strict : Fail in any environment}', function (DeploymentCheck $check): int {
    $issues = $check->issues();
    $strict = $check->isStrict() || (bool) $this->option('strict');

    foreach ($issues as $issue) {
        $line = sprintf('%s (%s)', $issue->code, $issue->key);
        $strict ? $this->error($line) : $this->warn($line);
    }

    if ($issues === []) {
        $this->info('Deployment configuration passed every check.');

        return 0;
    }

    if (! $strict) {
        $this->line(sprintf('%d issue(s); not enforced in the "%s" environment.', count($issues), app()->environment()));

        return 0;
    }

    return 1;
})->purpose('Refuse unsafe staging/production configuration before migrating');
