<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Enums\CohortRole;
use App\Enums\ItemType;
use App\Enums\OrganizationRole;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Organization;
use App\Models\User;
use App\Support\Analytics\ItemStatisticsReconciler;
use App\Support\Analytics\ItemStatisticsRollup;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use StudyLoop\Scheduler\StudyDay;

/**
 * Synthetic load for the learner's due queue (docs/operations/performance.md).
 *
 * Builds one cohort with `learners` × `items` cards, each reviewed
 * `reviews` times (learners × items × reviews logs, 1,000,000 by
 * default), then times the queries a learner's review page runs and the
 * nightly analytics over that volume. Everything it writes is synthetic
 * and lives under an organization named `load-test-<suffix>`; it is meant
 * for a scratch database only and refuses staging and production.
 */
final class DueQueueLoadTest
{
    private const INSERT_ROWS = 400;

    private const ITEMS_PER_DECK = 125;

    public function __construct(
        private readonly CreateItem $createItem,
        private readonly CreateDeck $createDeck,
        private readonly SetDeckItems $setDeckItems,
        private readonly PublishDeck $publishDeck,
        private readonly ItemStatisticsRollup $rollup,
        private readonly ItemStatisticsReconciler $reconciler,
    ) {}

    /**
     * @param  Closure(string): void  $progress
     * @return array{
     *     logs: int, states: int, seed_seconds: float,
     *     due_queue_ms: array{median: float, p95: float, max: float}, reviewed_on_ms: array{median: float, p95: float, max: float},
     *     queries_per_page: int, plans: list<array{sql: string, plan: list<string>}>,
     *     rollup_seconds: float, verify_seconds: float, verify_issues: int
     * }
     */
    public function run(int $learners, int $items, int $reviews, int $samples, Closure $progress): array
    {
        if (in_array(config('app.env'), ['staging', 'production'], true)) {
            throw new RuntimeException('The load test writes a million synthetic rows; run it against a scratch database only.');
        }
        if ($learners < 1 || $items < 1 || $reviews < 1 || $samples < 1) {
            throw new RuntimeException('Learners, items, reviews and samples must be at least 1.');
        }

        $started = hrtime(true);
        $today = StudyDay::fromDate(now()->utc()->toDateString());
        [$cohort, $learnerIds] = $this->seed($learners, $items, $reviews, $today, $progress);
        $seedSeconds = (hrtime(true) - $started) / 1e9;

        $progress('Timing the review page queries…');
        $sampleIds = array_values(array_unique(array_map(
            fn (int $i): int => $learnerIds[intdiv($i * count($learnerIds), $samples)],
            range(0, $samples - 1),
        )));
        $queueTimes = [];
        $countTimes = [];
        $firstPage = [];

        foreach ($sampleIds as $index => $learnerId) {
            $learner = User::query()->findOrFail($learnerId);
            if ($index === 0) {
                DB::flushQueryLog();
                DB::enableQueryLog();
            }

            $t = hrtime(true);
            DueQueue::for($learner, $cohort, $today);
            $queueTimes[] = (hrtime(true) - $t) / 1e6;

            $t = hrtime(true);
            DueQueue::reviewedOn($learner, $cohort, $today);
            $countTimes[] = (hrtime(true) - $t) / 1e6;

            if ($index === 0) {
                $firstPage = DB::getQueryLog();
                DB::disableQueryLog();
            }
        }

        $queries = count($firstPage);
        $sql = array_values(array_unique(array_map(fn (array $query): string => (string) $query['query'], $firstPage)));

        $plans = [];
        foreach ($sql as $statement) {
            $plans[] = ['sql' => $statement, 'plan' => $this->plan($statement)];
        }

        $progress('Running the analytics rollup…');
        $t = hrtime(true);
        $this->rollup->run($cohort, now()->utc()->addMinute());
        $rollupSeconds = (hrtime(true) - $t) / 1e9;

        $progress('Reconciling…');
        $t = hrtime(true);
        $issues = $this->reconciler->issues($cohort->id);
        $verifySeconds = (hrtime(true) - $t) / 1e9;

        return [
            'logs' => $learners * $items * $reviews,
            'states' => $learners * $items,
            'seed_seconds' => round($seedSeconds, 1),
            'due_queue_ms' => self::summary($queueTimes),
            'reviewed_on_ms' => self::summary($countTimes),
            'queries_per_page' => $queries,
            'plans' => $plans,
            'rollup_seconds' => round($rollupSeconds, 2),
            'verify_seconds' => round($verifySeconds, 2),
            'verify_issues' => count($issues),
        ];
    }

    /**
     * @param  Closure(string): void  $progress
     * @return array{0: Cohort, 1: list<int>}
     */
    private function seed(int $learners, int $items, int $reviews, StudyDay $today, Closure $progress): array
    {
        $suffix = Str::lower(Str::random(8));
        $now = now()->utc();
        $password = Hash::make(Str::random(32));

        $organization = Organization::query()->create(['name' => 'Load test '.$suffix, 'slug' => 'load-test-'.$suffix]);
        $course = Course::query()->create(['organization_id' => $organization->id, 'code' => 'LOAD'.Str::upper(Str::substr($suffix, 0, 4)), 'title' => 'Load test course']);
        $cohort = Cohort::query()->create(['course_id' => $course->id, 'name' => 'Load test cohort']);

        $instructor = User::query()->create(['name' => 'Load instructor', 'email' => "instructor+{$suffix}@load.test", 'password' => $password]);
        $organization->members()->attach($instructor, ['role' => OrganizationRole::Member->value]);
        $cohort->members()->attach($instructor, ['role' => CohortRole::Instructor->value]);

        $progress(sprintf('Creating %d items and a published deck…', $items));
        $itemIds = [];
        for ($i = 1; $i <= $items; $i++) {
            $itemIds[] = $this->createItem->handle($instructor, $course, ItemType::ShortAnswer, [
                'prompt' => sprintf('Synthetic load-test question %d?', $i),
                'accepted_answers' => [sprintf('answer %d', $i)],
            ])->id;
        }
        // Decks hold at most 200 items, so larger runs get several decks.
        /** @var array<int, int> $deckVersionOf item id => deck version id */
        $deckVersionOf = [];
        foreach (array_chunk($itemIds, self::ITEMS_PER_DECK) as $number => $chunk) {
            $deck = $this->createDeck->handle($instructor, $cohort, sprintf('Load test deck %d', $number + 1));
            $this->setDeckItems->handle($deck, $chunk);
            $versionId = $this->publishDeck->handle($instructor, $deck)->id;
            $deckVersionOf += array_fill_keys($chunk, $versionId);
        }

        $progress(sprintf('Inserting %d learners…', $learners));
        $learnerIds = [];
        DB::transaction(function () use ($learners, $suffix, $password, $now, $organization, $cohort, &$learnerIds): void {
            foreach (array_chunk(range(1, $learners), self::INSERT_ROWS) as $chunk) {
                DB::table('users')->insert(array_map(fn (int $n): array => [
                    'name' => 'Load learner '.$n,
                    'email' => "learner{$n}+{$suffix}@load.test",
                    'password' => $password,
                    'timezone' => 'UTC',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
            $learnerIds = DB::table('users')->where('email', 'like', "learner%+{$suffix}@load.test")->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

            foreach (array_chunk($learnerIds, self::INSERT_ROWS) as $chunk) {
                DB::table('organization_user')->insert(array_map(fn (int $id): array => ['organization_id' => $organization->id, 'user_id' => $id, 'role' => OrganizationRole::Member->value, 'created_at' => $now, 'updated_at' => $now], $chunk));
                DB::table('cohort_user')->insert(array_map(fn (int $id): array => ['cohort_id' => $cohort->id, 'user_id' => $id, 'role' => CohortRole::Learner->value, 'created_at' => $now, 'updated_at' => $now], $chunk));
            }
        });

        $progress(sprintf('Inserting %d review states and %d review logs…', $learners * $items, $learners * $items * $reviews));
        $firstDay = $today->addDays(-$reviews * 7);
        foreach ($learnerIds as $n => $learnerId) {
            DB::transaction(function () use ($learnerId, $n, $itemIds, $reviews, $firstDay, $today, $cohort, $deckVersionOf, $now): void {
                $states = [];
                $logs = [];
                foreach ($itemIds as $i => $itemId) {
                    // Spread due dates from two weeks ago to two weeks ahead.
                    $dueOn = $today->addDays((($n * 31 + $i * 17) % 29) - 14);
                    for ($r = 1; $r <= $reviews; $r++) {
                        $day = $firstDay->addDays(($r - 1) * 7 + ($i % 7));
                        $correct = (($n + $i + $r) % 3) !== 0;
                        $logs[] = [
                            'user_id' => $learnerId,
                            'cohort_id' => $cohort->id,
                            'item_id' => $itemId,
                            'deck_version_id' => $deckVersionOf[$itemId],
                            'item_version' => 1,
                            'idempotency_key' => sprintf('load-%d-%d-%d', $learnerId, $itemId, $r),
                            'state_version' => $r - 1,
                            'response' => '{"text":"synthetic"}',
                            'request_sha256' => hash('sha256', $learnerId.':'.$itemId.':'.$r),
                            'correct' => $correct,
                            'grade' => $correct ? 4 : 1,
                            'grading_rules' => 2,
                            'algorithm' => 'sm2',
                            'answered_at' => Carbon::parse($day->toString(), 'UTC')->addHours(12)->toDateTimeString(),
                            'timezone' => 'UTC',
                            'study_day' => $day->toString(),
                            'due_on' => $dueOn->toString(),
                            'elapsed_ms' => null,
                        ];
                    }
                    $states[] = [
                        'user_id' => $learnerId,
                        'cohort_id' => $cohort->id,
                        'item_id' => $itemId,
                        'algorithm' => 'sm2',
                        'repetitions' => $reviews,
                        'interval_days' => 6,
                        'ease_hundredths' => 250,
                        'due_on' => $dueOn->toString(),
                        'last_reviewed_on' => $firstDay->addDays(($reviews - 1) * 7 + ($i % 7))->toString(),
                        'review_count' => $reviews,
                        'version' => $reviews,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($states, self::INSERT_ROWS) as $chunk) {
                    DB::table('review_states')->insert($chunk);
                }
                foreach (array_chunk($logs, self::INSERT_ROWS) as $chunk) {
                    DB::table('review_logs')->insert($chunk);
                }
            });

            if (($n + 1) % 250 === 0) {
                $progress(sprintf('  %d of %d learners', $n + 1, count($learnerIds)));
            }
        }

        return [$cohort, $learnerIds];
    }

    /**
     * The database's plan for a statement, one line per step (SQLite or MySQL).
     *
     * @return list<string>
     */
    private function plan(string $sql): array
    {
        $bindings = array_fill(0, substr_count($sql, '?'), 1);

        if (DB::getDriverName() === 'sqlite') {
            return array_map(fn (object $row): string => (string) $row->detail, DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings));
        }

        return array_map(fn (object $row): string => (string) json_encode($row), DB::select('EXPLAIN '.$sql, $bindings));
    }

    /**
     * @param  list<float>  $times
     * @return array{median: float, p95: float, max: float}
     */
    private static function summary(array $times): array
    {
        sort($times);
        $rank = fn (float $share): float => $times[max(0, (int) ceil($share * count($times)) - 1)];

        return ['median' => round($rank(0.5), 2), 'p95' => round($rank(0.95), 2), 'max' => round((float) end($times), 2)];
    }
}
