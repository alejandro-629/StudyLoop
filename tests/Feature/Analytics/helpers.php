<?php

declare(strict_types=1);

use App\Actions\Reviews\SubmitReview;
use App\Enums\CohortRole;
use App\Enums\OrganizationRole;
use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\User;

require_once __DIR__.'/../Reviews/helpers.php';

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
