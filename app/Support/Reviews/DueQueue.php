<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Enums\ItemStatus;
use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\ItemReviewState;
use App\Models\ReviewLog;
use App\Models\User;
use App\Support\Items\PublishedDecks;
use StudyLoop\Scheduler\StudyDay;

/**
 * A learner's cards for a study day: every item of the cohort's latest
 * published deck versions that is new or due on or before that day.
 * Cards seen before come first (earliest due date first), then new cards
 * in deck order. An item in two decks appears once, under the first deck
 * by title. Only what {@see PublishedDecks} shows is ever queued.
 */
final class DueQueue
{
    /**
     * @return list<DueCard>
     */
    public static function for(User $learner, Cohort $cohort, StudyDay $today): array
    {
        $versions = PublishedDecks::forMember($learner, $cohort)->load('deck')
            ->sortBy(fn (DeckVersion $version): string => $version->deck->title)
            ->values();

        /** @var array<int, ItemReviewState> $states */
        $states = ItemReviewState::query()
            ->where('user_id', $learner->id)
            ->where('cohort_id', $cohort->id)
            ->get()
            ->keyBy('item_id')
            ->all();

        // A card retired after publishing (e.g. by an upheld dispute)
        // leaves the queue at once, without waiting for a new deck version.
        $itemIds = $versions->flatMap(fn (DeckVersion $version): array => array_column($version->items, 'item_id'))->unique()->values()->all();
        $seen = $itemIds === [] ? [] : array_fill_keys(
            Item::query()->whereIn('id', $itemIds)->where('status', ItemStatus::Retired->value)->pluck('id')->all(),
            true,
        );
        $due = [];
        $new = [];

        foreach ($versions as $version) {
            foreach ($version->itemsForLearner() as $item) {
                if (isset($seen[$item['item_id']])) {
                    continue;
                }
                $seen[$item['item_id']] = true;

                $state = $states[$item['item_id']] ?? null;
                if ($state === null || $state->version === 0) {
                    $new[] = new DueCard($version->id, $version->deck->title, $item, 0, null);

                    continue;
                }

                $dueOn = $state->due_on?->format('Y-m-d');
                if ($dueOn !== null && $dueOn <= $today->toString()) {
                    $due[] = new DueCard($version->id, $version->deck->title, $item, $state->version, $dueOn);
                }
            }
        }

        // Stable: equal due dates keep deck order.
        usort($due, fn (DueCard $a, DueCard $b): int => strcmp((string) $a->dueOn, (string) $b->dueOn));

        return [...$due, ...$new];
    }

    /**
     * Answers the learner gave on the study day in this cohort.
     *
     * A half-open range rather than `whereDate`: wrapping the column in
     * DATE() (MySQL) or strftime() (SQLite) stops the database from using
     * the (user_id, cohort_id, study_day) index and turned this count into
     * a scan of every log the learner ever wrote in the cohort.
     */
    public static function reviewedOn(User $learner, Cohort $cohort, StudyDay $day): int
    {
        return ReviewLog::query()
            ->where('user_id', $learner->id)
            ->where('cohort_id', $cohort->id)
            ->where('study_day', '>=', $day->toString())
            ->where('study_day', '<', $day->addDays(1)->toString())
            ->count();
    }
}
