<?php

declare(strict_types=1);

use App\Jobs\RollupCohortAnalytics;
use App\Models\Cohort;
use App\Support\Analytics\ItemStatisticsRollup;
use App\Support\Deployment\DeploymentCheck;
use App\Support\Reviews\ReviewLogReplayer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Schedule::command('analytics:rollup --queue')
    ->dailyAt((string) config('studyloop.analytics.rollup_at'))
    ->timezone('UTC')
    ->onOneServer();

// Rebuilds item statistics (difficulty, discrimination) from review logs
// answered before the start of the current minute. With --queue one job
// per cohort goes to the analytics queue; otherwise it runs here.
Artisan::command('analytics:rollup {--cohort= : Only this cohort id} {--queue : Dispatch jobs instead of running inline}', function (ItemStatisticsRollup $rollup): int {
    $through = now()->utc()->startOfMinute();
    $cohort = $this->option('cohort');

    $cohorts = Cohort::query()
        ->when(is_numeric($cohort), fn ($query) => $query->whereKey((int) $cohort))
        ->orderBy('id')
        ->pluck('id');

    if (is_numeric($cohort) && $cohorts->isEmpty()) {
        $this->error(sprintf('No cohort %d.', (int) $cohort));

        return 1;
    }

    foreach ($cohorts as $id) {
        if ($this->option('queue')) {
            RollupCohortAnalytics::dispatch($id, $through->toIso8601String());

            continue;
        }

        $written = $rollup->run(Cohort::query()->findOrFail($id), $through);
        $this->line(sprintf('cohort %d: %d item version(s)', $id, $written));
    }

    $this->info(sprintf(
        '%s %d cohort(s) through %s UTC.',
        $this->option('queue') ? 'Queued' : 'Rolled up',
        $cohorts->count(),
        $through->format('Y-m-d H:i'),
    ));

    return 0;
})->purpose('Rebuild cohort item statistics from review logs');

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
