<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Enums\ItemType;
use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Publishes a deck with one multiple-choice, one cloze and one
 * short-answer item (in that order) for the cohort.
 *
 * @return array{version: DeckVersion, mc: Item, cloze: Item, short: Item}
 */
function reviewDeck(User $instructor, Cohort $cohort, string $title = 'HTTP caching'): array
{
    $course = $cohort->course()->sole();
    $create = app(CreateItem::class);

    $mc = $create->handle($instructor, $course, ItemType::MultipleChoice, [
        'prompt' => 'Which directive forbids storing a response?',
        'choices' => ['no-cache', 'no-store', 'max-age=0'],
        'correct_choice' => 1,
    ]);
    $cloze = $create->handle($instructor, $course, ItemType::Cloze, [
        'prompt' => 'An {{ETag|entity tag}} lets a cache {{revalidate}} a response.',
    ]);
    $short = $create->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which status code means “Not Modified”?',
        'accepted_answers' => ['304', '304 Not Modified'],
    ]);

    $deck = app(CreateDeck::class)->handle($instructor, $cohort, $title);
    app(SetDeckItems::class)->handle($deck, [$mc->id, $cloze->id, $short->id]);

    return ['version' => app(PublishDeck::class)->handle($instructor, $deck), 'mc' => $mc, 'cloze' => $cloze, 'short' => $short];
}

/**
 * A fresh, valid idempotency key.
 */
function reviewKey(): string
{
    return (string) Str::uuid();
}
