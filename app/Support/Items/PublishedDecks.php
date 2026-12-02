<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a cohort member may study: the latest published version of each
 * of the cohort's decks. Unpublished decks, draft items and other
 * cohorts' decks never appear; people outside the cohort get nothing.
 */
final class PublishedDecks
{
    /**
     * @return Collection<int, DeckVersion>
     */
    public static function forMember(User $user, Cohort $cohort): Collection
    {
        if ($user->cohortRole($cohort) === null) {
            return new Collection;
        }

        return DeckVersion::query()
            ->whereIn('deck_id', fn ($query) => $query->select('id')->from('decks')->where('cohort_id', $cohort->id))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('deck_versions as newer')
                ->whereColumn('newer.deck_id', 'deck_versions.deck_id')
                ->whereColumn('newer.version', '>', 'deck_versions.version'))
            ->orderBy('deck_id')
            ->get();
    }
}
