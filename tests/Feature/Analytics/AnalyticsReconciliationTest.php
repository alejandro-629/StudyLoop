<?php

declare(strict_types=1);

use App\Enums\CohortRole;
use App\Enums\OrganizationRole;
use App\Models\ItemStatistic;
use App\Models\User;
use App\Support\Analytics\ItemStatisticsCalculator;
use App\Support\Analytics\ItemStatisticsReconciler;
use App\Support\Analytics\ItemStatisticsRollup;
use App\Support\Analytics\ReconciliationIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
});

/**
 * @return list<string> "card:code" or "card:code:field" per issue
 */
function reconciliationCodes(array $deck, ?int $cohortId = null): array
{
    $names = [$deck['mc']->id => 'mc', $deck['cloze']->id => 'cloze', $deck['short']->id => 'short'];

    return array_map(
        fn (ReconciliationIssue $issue): string => implode(':', array_filter([
            $issue->itemId === null ? 'cohort' : $names[$issue->itemId].($issue->itemVersion === 1 ? '' : ' v'.$issue->itemVersion),
            $issue->code,
            $issue->field,
        ])),
        app(ItemStatisticsReconciler::class)->issues($cohortId),
    );
}

/**
 * The stored rows without the time they were written.
 *
 * @return list<array<string, mixed>>
 */
function storedFigures(): array
{
    return ItemStatistic::query()->orderBy('cohort_id')->orderBy('item_id')->orderBy('item_version')->get()
        ->map(fn (ItemStatistic $row): array => collect($row->getAttributes())->except(['id', 'computed_at'])->all())
        ->all();
}

it('reconciles a fresh rollup with the review logs, retries included', function (): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();
    $this->travel(1)->days();
    answerCard($learners[4], $cohort, $deck['version'], $deck['mc'], true, 1);
    answerCard($learners[0], $cohort, $deck['version'], $deck['short'], false, 1);
    $this->travel(1)->minutes();

    app(ItemStatisticsRollup::class)->run($cohort, now());

    expect(reconciliationCodes($deck))->toBe([]);
    $this->artisan('analytics:verify')
        ->expectsOutputToContain('Stored item statistics match the review logs.')
        ->assertExitCode(0);
});

it('stays reconciled when answers arrive after the cut-off', function (): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($cohort, now());

    // Answered after the rollup's cut-off: next night's rollup counts it.
    answerCard($learners[1], $cohort, $deck['version'], $deck['short'], true, 1);

    expect(reconciliationCodes($deck))->toBe([]);
});

it('writes the same rows whatever the chunk size', function (int $chunk): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();
    $this->travel(1)->days();
    answerCard($learners[2], $cohort, $deck['version'], $deck['cloze'], true, 1);
    $this->travel(1)->minutes();

    $calculator = app(ItemStatisticsCalculator::class);
    (new ItemStatisticsRollup($calculator))->run($cohort, now());
    $reference = storedFigures();

    (new ItemStatisticsRollup($calculator, $chunk))->run($cohort, now());

    expect(storedFigures())->toBe($reference)
        ->and(reconciliationCodes($deck))->toBe([]);
})->with([1, 2, 7, 16]);

it('reports each way stored figures can disagree with the logs', function (Closure $tamper, array $expected): void {
    ['cohort' => $cohort, 'deck' => $deck] = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($cohort, now());

    $tamper($deck);

    expect(reconciliationCodes($deck, $cohort->id))->toBe($expected);
})->with([
    'a counter' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['mc']->id)->increment('reviews'), ['mc:count_mismatch:reviews']],
    'first answers' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['cloze']->id)->update(['first_correct' => 3, 'difficulty_permille' => 600]), ['cloze:count_mismatch:first_correct', 'cloze:difficulty_mismatch']],
    'learners and correct reviews' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['short']->id)->update(['learners' => 6, 'reviews_correct' => 0]), ['short:count_mismatch:learners', 'short:count_mismatch:reviews_correct']],
    'a deleted row' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['cloze']->id)->delete(), ['cloze:missing_row']],
    'a row nobody answered' => [function (array $deck): void {
        $row = ItemStatistic::query()->where('item_id', $deck['mc']->id)->sole()->replicate();
        $row->item_version = 9;
        $row->save();
    }, ['mc v9:extra_row']],
    'older definitions' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['mc']->id)->update(['rules_version' => 0]), ['mc:rules_version']],
    'a hidden group with figures' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['mc']->id)->update(['suppressed' => true]), ['mc:suppression_mismatch', 'mc:figures_on_suppressed']],
    'a large group hidden properly' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['mc']->id)->update(['suppressed' => true, 'difficulty_permille' => null, 'discrimination_milli' => null]), ['mc:suppression_mismatch']],
    'a nudged difficulty' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['short']->id)->update(['difficulty_permille' => 201]), ['short:difficulty_mismatch']],
    'rows from two runs' => [fn (array $deck) => ItemStatistic::query()->where('item_id', $deck['mc']->id)->update(['computed_through' => now()->subDay()]), ['cohort:mixed_cut_off']],
]);

it('lists the issues and fails the verify command', function (): void {
    ['cohort' => $cohort, 'deck' => $deck] = analyticsCohort();
    $other = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($cohort, now());
    app(ItemStatisticsRollup::class)->run($other['cohort'], now());
    ItemStatistic::query()->where('item_id', $deck['mc']->id)->increment('reviews_correct');

    $this->artisan('analytics:verify')
        ->expectsOutputToContain(sprintf('cohort %d, item %d v1: count_mismatch (reviews_correct)', $cohort->id, $deck['mc']->id))
        ->expectsOutputToContain('1 issue(s)')
        ->assertExitCode(1);

    $this->artisan('analytics:verify', ['--cohort' => $other['cohort']->id])->assertExitCode(0);
});

it('suppresses exactly the groups below the minimum', function (int $minimum, bool $suppressed): void {
    config(['studyloop.analytics.minimum_group' => $minimum]);
    ['cohort' => $cohort, 'deck' => $deck] = analyticsCohort();

    app(ItemStatisticsRollup::class)->run($cohort, now());

    // Every card was answered by exactly five learners.
    $rows = ItemStatistic::query()->orderBy('item_id')->get();
    expect($rows)->toHaveCount(3);
    foreach ($rows as $row) {
        expect($row->learners)->toBe(5)
            ->and($row->suppressed)->toBe($suppressed)
            ->and($row->difficulty_permille === null)->toBe($suppressed)
            ->and($row->discrimination_milli === null)->toBe($suppressed)
            ->and($row->discrimination_learners)->toBe($suppressed ? 0 : 5)
            ->and($row->discrimination_note)->toBe($suppressed ? ItemStatisticsCalculator::NOTE_SUPPRESSED : null);
    }

    expect(reconciliationCodes($deck))->toBe([]);
})->with([
    'two' => [2, false],
    'four' => [4, false],
    'five, the group size' => [5, false],
    'six, one more' => [6, true],
    'ten' => [10, true],
]);

it('flags groups the new threshold would treat differently until the rollup reruns', function (): void {
    ['cohort' => $cohort, 'deck' => $deck] = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($cohort, now());

    config(['studyloop.analytics.minimum_group' => 6]);

    expect(reconciliationCodes($deck))->toBe(['mc:suppression_mismatch', 'cloze:suppression_mismatch', 'short:suppression_mismatch']);

    app(ItemStatisticsRollup::class)->run($cohort, now());
    expect(reconciliationCodes($deck))->toBe([]);
});

it('derives no discrimination when too few in a large enough group answered other items', function (): void {
    $staff = cohortWithStaff();
    $deck = reviewDeck($staff['instructor'], $staff['cohort']);
    $learners = [$staff['learner']];
    for ($i = 0; $i < 5; $i++) {
        $learner = User::factory()->create();
        $staff['organization']->members()->attach($learner, ['role' => OrganizationRole::Member->value]);
        $staff['cohort']->members()->attach($learner, ['role' => CohortRole::Learner->value]);
        $learners[] = $learner;
    }

    // Six learners answer the multiple choice card; only four of them, the
    // cloze card. The cloze group (4) is suppressed and the multiple choice
    // card has a rest score for four learners only, below the minimum of 5.
    foreach ($learners as $index => $learner) {
        answerCard($learner, $staff['cohort'], $deck['version'], $deck['mc'], $index % 2 === 0);
        if ($index < 4) {
            answerCard($learner, $staff['cohort'], $deck['version'], $deck['cloze'], $index < 2);
        }
    }
    $this->travel(1)->minutes();

    app(ItemStatisticsRollup::class)->run($staff['cohort'], now());

    $mc = ItemStatistic::query()->where('item_id', $deck['mc']->id)->sole();
    $cloze = ItemStatistic::query()->where('item_id', $deck['cloze']->id)->sole();

    expect([$mc->learners, $mc->suppressed, $mc->difficulty_permille, $mc->discrimination_milli, $mc->discrimination_learners, $mc->discrimination_note])
        ->toBe([6, false, 500, null, 4, ItemStatisticsCalculator::NOTE_TOO_FEW_WITH_OTHER_ITEMS])
        ->and([$cloze->learners, $cloze->suppressed, $cloze->difficulty_permille])->toBe([4, true, null])
        ->and(reconciliationCodes($deck))->toBe([]);
});
