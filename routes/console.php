<?php

declare(strict_types=1);

use App\Jobs\RollupCohortAnalytics;
use App\Models\Cohort;
use App\Support\Analytics\ItemStatisticsReconciler;
use App\Support\Analytics\ItemStatisticsRollup;
use App\Support\Demo\DemoReset;
use App\Support\Deployment\DeploymentCheck;
use App\Support\Reviews\DueQueueLoadTest;
use App\Support\Reviews\ReviewLogReplayer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Schedule::command('analytics:rollup --queue')
    ->dailyAt((string) config('studyloop.analytics.rollup_at'))
    ->timezone('UTC')
    ->onOneServer();

// The public demo goes back to its seeded state every day.
if (config('studyloop.demo.public') === true) {
    Schedule::command('demo:reset --yes')
        ->dailyAt((string) config('studyloop.demo.reset_at'))
        ->timezone('UTC')
        ->onOneServer();
}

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

// Recounts the review logs behind the stored item statistics with grouped
// SQL (not the rollup's code path) and lists every disagreement by code.
// Read-only; exits 1 when anything disagrees.
Artisan::command('analytics:verify {--cohort= : Only this cohort id}', function (ItemStatisticsReconciler $reconciler): int {
    $cohort = $this->option('cohort');
    $issues = $reconciler->issues(is_numeric($cohort) ? (int) $cohort : null);

    foreach ($issues as $issue) {
        $this->error($issue->describe());
    }

    if ($issues !== []) {
        $this->line(sprintf('%d issue(s); rerun analytics:rollup for the cohorts listed.', count($issues)));

        return 1;
    }

    $this->info('Stored item statistics match the review logs.');

    return 0;
})->purpose('Check stored item statistics against a recount of the review logs');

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

// Fills a scratch database with a synthetic cohort (1,000,000 review logs
// by default), then times the review page's due-queue queries, prints their
// query plans and times the analytics rollup and reconciliation over it.
// Refuses staging and production. See docs/operations/performance.md.
Artisan::command('reviews:load-test {--learners=2000} {--items=250} {--reviews=2 : Reviews per card} {--samples=50 : Learners timed}', function (DueQueueLoadTest $loadTest): int {
    $result = $loadTest->run(
        (int) $this->option('learners'),
        (int) $this->option('items'),
        (int) $this->option('reviews'),
        (int) $this->option('samples'),
        fn (string $line) => $this->line($line),
    );

    $this->newLine();
    $this->table(['Measure', 'Value'], [
        ['review logs', number_format($result['logs'])],
        ['review states', number_format($result['states'])],
        ['seeding (s)', $result['seed_seconds']],
        ['due queue median / p95 / max (ms)', implode(' / ', $result['due_queue_ms'])],
        ['answers today median / p95 / max (ms)', implode(' / ', $result['reviewed_on_ms'])],
        ['queries per review page', $result['queries_per_page']],
        ['analytics rollup (s)', $result['rollup_seconds']],
        ['analytics:verify (s)', $result['verify_seconds']],
        ['reconciliation issues', $result['verify_issues']],
    ]);

    foreach ($result['plans'] as $plan) {
        $this->newLine();
        $this->line($plan['sql']);
        foreach ($plan['plan'] as $step) {
            $this->line('  '.$step);
        }
    }

    return $result['verify_issues'] === 0 ? 0 : 1;
})->purpose('Load-test the due queue and analytics on a scratch database');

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

// Drops every table and seeds the synthetic demo again. Only locally or on
// the public demo, never in production, and never while the database holds
// an organization the demo seeders don't create. Refusals are printed by
// code before anything is deleted; exit 2 when refused.
Artisan::command('demo:reset {--yes : Confirm that every table is dropped}', function (DemoReset $reset): int {
    $refusals = $reset->refusals((bool) $this->option('yes'));

    if ($refusals !== []) {
        foreach ($refusals as $code) {
            $this->error("refused: {$code}");
        }

        return 2;
    }

    $reset->run(fn (string $line) => $this->line($line));
    $this->info(sprintf('Demo reset to its seeded state (%s).', config('studyloop.version')));

    return 0;
})->purpose('Reset the synthetic demo to its seeded state');
