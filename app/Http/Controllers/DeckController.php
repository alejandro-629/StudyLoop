<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Decks\CreateDeck;
use App\Models\Cohort;
use App\Models\User;
use App\Support\Items\PublishedDecks;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A cohort's decks. Instructors and org admins see every deck with its
 * working state and can open the builder; everyone else in the cohort
 * sees only the latest published versions, without answer keys.
 */
final class DeckController extends Controller
{
    public function index(Request $request, Cohort $cohort): View
    {
        Gate::authorize('viewPublishedDecks', $cohort);

        /** @var User $user */
        $user = $request->user();
        $cohort->load('course');

        if ($user->can('manageDecks', $cohort)) {
            return view('decks.manage', [
                'cohort' => $cohort,
                'decks' => $cohort->decks()
                    ->withCount('items')
                    ->with('latestVersion')
                    ->orderBy('title')
                    ->get(),
            ]);
        }

        $versions = PublishedDecks::forMember($user, $cohort)->load('deck');

        return view('decks.published', [
            'cohort' => $cohort,
            'versions' => $versions->sortBy(fn ($version) => $version->deck->title)->values(),
        ]);
    }

    public function store(Request $request, Cohort $cohort, CreateDeck $create): RedirectResponse
    {
        Gate::authorize('manageDecks', $cohort);

        /** @var User $user */
        $user = $request->user();
        $deck = $create->handle($user, $cohort, (string) $request->input('title', ''));

        return redirect()
            ->route('decks.show', [$cohort, $deck])
            ->with('status', __('Deck “:title” created. Add items, then publish it.', ['title' => $deck->title]));
    }
}
