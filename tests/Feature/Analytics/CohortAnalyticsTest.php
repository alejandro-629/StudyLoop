<?php

declare(strict_types=1);

use App\Actions\Reviews\SubmitReview;
use App\Enums\CohortRole;
use App\Enums\OrganizationRole;
use App\Jobs\RollupCohortAnalytics;
use App\Livewire\Analytics\CohortAnalytics;
use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\ItemStatistic;
use App\Models\Organization;
use App\Models\User;
use App\Support\Analytics\ItemStatisticsCalculator;
use App\Support\Analytics\ItemStatisticsRollup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__.'/../Reviews/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
});

/**
 * Answers a new card right or wrong.
 */
function answerCard(User $learner, Cohort $cohort, DeckVersion $version, Item $item, bool $correct, int $stateVersion = 0): void
{
    $response = match ($item->type->value) {
        'multiple_choice' => ['choice' => $correct ? 1 : 0],
        'cloze' => ['blanks' => $correct ? ['ETag', 'revalidate'] : ['tag', 'drop']],
        default => ['text' => $correct ? '304' : 'nope'],
    };

    app(SubmitReview::class)->handle($learner, $cohort, $version->id, $item->id, $stateVersion, $response, null, reviewKey());
}

/**
 * The staff cohort with four more learners (five in all) who answered
 * the review deck's items in the pattern of the worked example:
 * multiple choice 3 of 5 right, cloze 2 of 5, short answer 1 of 5.
 *
 * @return array<string, mixed>
 */
function analyticsCohort(): array
{
    $staff = cohortWithStaff();
    $learners = [$staff['learner']];
    for ($i = 0; $i < 4; $i++) {
        $learner = User::factory()->create();
        $staff['organization']->members()->attach($learner, ['role' => OrganizationRole::Member->value]);
        $staff['cohort']->members()->attach($learner, ['role' => CohortRole::Learner->value]);
        $learners[] = $learner;
    }

    $deck = reviewDeck($staff['instructor'], $staff['cohort']);
    $pattern = ['mc' => [true, true, true, false, false], 'cloze' => [true, true, false, false, false], 'short' => [true, false, false, false, false]];

    foreach ($pattern as $card => $answers) {
        foreach ($answers as $index => $correct) {
            answerCard($learners[$index], $staff['cohort'], $deck['version'], $deck[$card], $correct);
        }
    }

    // The rollup counts answers strictly before its cut-off.
    test()->travel(1)->minutes();

    return [...$staff, 'learners' => $learners, 'deck' => $deck];
}

it('rolls up first-try difficulty and discrimination from the review logs', function (): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();

    // A later retry counts as a review but never as a first attempt.
    $this->travel(1)->days();
    answerCard($learners[4], $cohort, $deck['version'], $deck['mc'], true, 1);
    $this->travel(1)->minutes();

    $written = app(ItemStatisticsRollup::class)->run($cohort, now());

    $rows = ItemStatistic::query()->where('cohort_id', $cohort->id)->orderBy('item_id')->get();

    expect($written)->toBe(3)
        ->and($rows->map(fn (ItemStatistic $row): array => [
            $row->item_id, $row->learners, $row->first_correct, $row->reviews, $row->reviews_correct,
            $row->suppressed, $row->difficulty_permille, $row->discrimination_milli, $row->rules_version,
        ])->all())->toBe([
            [$deck['mc']->id, 5, 3, 6, 4, false, 600, 612, ItemStatisticsCalculator::RULES_VERSION],
            [$deck['cloze']->id, 5, 2, 5, 2, false, 400, 764, ItemStatisticsCalculator::RULES_VERSION],
            [$deck['short']->id, 5, 1, 5, 1, false, 200, 559, ItemStatisticsCalculator::RULES_VERSION],
        ]);
});

it('only counts answers before the cut-off and gives the same rows when rerun', function (): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();
    $cutOff = now();

    $this->travel(1)->days();
    answerCard($learners[4], $cohort, $deck['version'], $deck['mc'], true, 1);

    $rollup = app(ItemStatisticsRollup::class);
    $rollup->run($cohort, $cutOff);
    $first = ItemStatistic::query()->orderBy('item_id')->get()->map->only(['item_id', 'reviews', 'difficulty_permille', 'discrimination_milli', 'computed_through'])->all();

    $this->travel(1)->hours();
    $rollup->run($cohort, $cutOff);
    $second = ItemStatistic::query()->orderBy('item_id')->get()->map->only(['item_id', 'reviews', 'difficulty_permille', 'discrimination_milli', 'computed_through'])->all();

    expect($second)->toEqual($first)
        ->and($first[0]['reviews'])->toBe(5)
        ->and(ItemStatistic::query()->count())->toBe(3);
});

it('suppresses item versions answered by fewer learners than the minimum', function (): void {
    $staff = cohortWithStaff();
    $deck = reviewDeck($staff['instructor'], $staff['cohort']);
    answerCard($staff['learner'], $staff['cohort'], $deck['version'], $deck['mc'], true);
    $this->travel(1)->minutes();

    app(ItemStatisticsRollup::class)->run($staff['cohort'], now());

    $row = ItemStatistic::query()->sole();
    expect([$row->learners, $row->suppressed, $row->difficulty_permille, $row->discrimination_milli, $row->discrimination_note])
        ->toBe([1, true, null, null, ItemStatisticsCalculator::NOTE_SUPPRESSED]);

    Livewire::actingAs($staff['instructor'])->test(CohortAnalytics::class, ['cohort' => $staff['cohort']])
        ->assertSee('data-suppressed', escape: false)
        ->assertSee('Hidden: fewer than 5 learners')
        ->assertDontSee('100.0 %');
});

it('keeps other cohorts out of a rollup', function (): void {
    ['cohort' => $cohort] = analyticsCohort();
    $other = cohortWithStaff();
    $otherDeck = reviewDeck($other['instructor'], $other['cohort']);
    answerCard($other['learner'], $other['cohort'], $otherDeck['version'], $otherDeck['mc'], false);

    app(ItemStatisticsRollup::class)->run($cohort, now());

    expect(ItemStatistic::query()->where('cohort_id', $other['cohort']->id)->exists())->toBeFalse()
        ->and(ItemStatistic::query()->where('cohort_id', $cohort->id)->sum('reviews'))->toBe(15);
});

it('runs inline from the command or queues one job per cohort on the analytics queue', function (): void {
    ['cohort' => $cohort] = analyticsCohort();
    $other = cohortWithStaff();

    $this->artisan('analytics:rollup', ['--cohort' => $cohort->id])
        ->expectsOutputToContain('Rolled up 1 cohort(s)')
        ->assertExitCode(0);
    expect(ItemStatistic::query()->where('cohort_id', $cohort->id)->count())->toBe(3);

    $this->artisan('analytics:rollup', ['--cohort' => 999999])->assertExitCode(1);

    Queue::fake();
    $this->artisan('analytics:rollup', ['--queue' => true])->assertExitCode(0);

    Queue::assertPushedOn('analytics', RollupCohortAnalytics::class, fn (RollupCohortAnalytics $job): bool => $job->cohortId === $cohort->id && $job->through === '2026-12-16T10:01:00+00:00');
    Queue::assertPushed(RollupCohortAnalytics::class, fn (RollupCohortAnalytics $job): bool => $job->cohortId === $other['cohort']->id);
    Queue::assertPushed(RollupCohortAnalytics::class, 2);
});

it('runs the job with the cut-off fixed at dispatch and ignores deleted cohorts', function (): void {
    ['cohort' => $cohort, 'deck' => $deck, 'learners' => $learners] = analyticsCohort();
    $job = new RollupCohortAnalytics($cohort->id, now()->toIso8601String());

    $this->travel(1)->days();
    answerCard($learners[4], $cohort, $deck['version'], $deck['mc'], true, 1);

    app()->call([$job, 'handle']);
    app()->call([new RollupCohortAnalytics(999999, now()->toIso8601String()), 'handle']);

    expect(ItemStatistic::query()->where('cohort_id', $cohort->id)->sum('reviews'))->toBe(15)
        ->and($job->uniqueId())->toBe((string) $cohort->id);
});

it('schedules the nightly rollup', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'analytics:rollup --queue'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('30 2 * * *');
});

it('shows staff the summary, chart and figures', function (string $who): void {
    $setup = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($setup['cohort'], now());

    $this->actingAs($setup[$who])->get(route('analytics.index', $setup['cohort']))
        ->assertOk()
        ->assertSee('data-summary', escape: false)
        ->assertSee('3 item versions have enough learners to show')
        ->assertSee('Median share correct on the first try: 40.0 %.')
        ->assertSee('No item needs attention.')
        ->assertSee('data-difficulty-chart', escape: false)
        ->assertSee('60.0 %')
        ->assertSee('0.612')
        ->assertSee('Good')
        ->assertSeeInOrder(['Which status code means', 'lets a cache', 'Which directive forbids'], escape: false);
})->with(['admin', 'instructor', 'ta']);

it('lists items with negative discrimination under needs attention', function (): void {
    ['cohort' => $cohort, 'deck' => $deck] = analyticsCohort();
    app(ItemStatisticsRollup::class)->run($cohort, now());
    ItemStatistic::query()->where('item_id', $deck['cloze']->id)->update(['discrimination_milli' => -120]);

    Livewire::actingAs(User::query()->findOrFail($cohort->members()->wherePivot('role', CohortRole::Instructor->value)->value('users.id')))
        ->withQueryParams(['show' => 'attention'])
        ->test(CohortAnalytics::class, ['cohort' => $cohort])
        ->assertSee('1 item needs attention.')
        ->assertSee('−0.120')
        ->assertSee('Negative — check the answer key')
        ->assertSee('data-item-stat="'.$deck['cloze']->id.':1"', escape: false)
        ->assertDontSee('data-item-stat="'.$deck['mc']->id.':1"', escape: false);
});

it('explains when nothing has been computed yet', function (): void {
    $staff = cohortWithStaff();

    $this->actingAs($staff['instructor'])->get(route('analytics.index', $staff['cohort']))
        ->assertOk()
        ->assertSee('Not computed yet.')
        ->assertDontSee('data-summary', escape: false);
});

it('refuses learners and other organizations', function (): void {
    $staff = cohortWithStaff();
    $other = Organization::factory()->create();
    $outsider = User::factory()->create();
    $other->members()->attach($outsider, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($staff['learner'])->get(route('analytics.index', $staff['cohort']))->assertForbidden();
    $this->actingAs($outsider)->get(route('analytics.index', $staff['cohort']))->assertForbidden();
});

it('sends guests to sign in', function (): void {
    $staff = cohortWithStaff();

    $this->get(route('analytics.index', $staff['cohort']))->assertRedirect(route('login'));
});

it('stops the page when a role is removed while it is open', function (): void {
    $staff = cohortWithStaff();
    $page = Livewire::actingAs($staff['ta'])->test(CohortAnalytics::class, ['cohort' => $staff['cohort']]);

    $staff['cohort']->members()->detach($staff['ta']);

    $page->call('$refresh')->assertForbidden();
});

it('links the dashboard to analytics for staff only', function (): void {
    $staff = cohortWithStaff();

    $this->actingAs($staff['ta'])->get(route('dashboard'))->assertSee(route('analytics.index', $staff['cohort']));
    $this->actingAs($staff['learner'])->get(route('dashboard'))->assertDontSee(route('analytics.index', $staff['cohort']));
});
