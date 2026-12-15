<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Actions\Reviews\SubmitReview;
use App\Enums\ItemType;
use App\Models\Cohort;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\MaterialVersion;
use App\Models\User;
use Illuminate\Support\Str;

require_once __DIR__.'/../Items/helpers.php';

const NO_STORE_SENTENCE = 'The no-store directive forbids storing the response.';

/**
 * A published deck citing ITEM_NOTES: a short-answer item whose span
 * states the answer, a multiple-choice item citing the Validators
 * section, an item whose span does not contain its answer and an item
 * with no source at all (in that order).
 *
 * @return array{material: MaterialVersion, version: DeckVersion, short: Item, mc: Item, offTopic: Item, unsourced: Item}
 */
function explainableDeck(User $instructor, Cohort $cohort): array
{
    $course = $cohort->course()->sole();
    $material = readyMaterial($instructor, $course);
    $create = app(CreateItem::class);

    $short = $create->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which directive forbids storing a response?',
        'accepted_answers' => ['no-store'],
        'source' => spanOf($material, 'Cache-Control', NO_STORE_SENTENCE),
    ]);
    $mc = $create->handle($instructor, $course, ItemType::MultipleChoice, [
        'prompt' => 'What lets a cache revalidate a response?',
        'choices' => ['Expires', 'ETag'],
        'correct_choice' => 1,
        'source' => spanOf($material, 'Validators', 'An ETag lets a cache revalidate.'),
    ]);
    $offTopic = $create->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which header carries caching directives?',
        'accepted_answers' => ['Cache-Control'],
        'source' => spanOf($material, 'Cache-Control', NO_STORE_SENTENCE),
    ]);
    $unsourced = $create->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which status code means “Not Modified”?',
        'accepted_answers' => ['304'],
    ]);

    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Why caching works');
    app(SetDeckItems::class)->handle($deck, [$short->id, $mc->id, $offTopic->id, $unsourced->id]);

    return [
        'material' => $material,
        'version' => app(PublishDeck::class)->handle($instructor, $deck),
        'short' => $short,
        'mc' => $mc,
        'offTopic' => $offTopic,
        'unsourced' => $unsourced,
    ];
}

/**
 * Stores a wrong answer to a new card.
 */
function answerWrongly(User $learner, Cohort $cohort, DeckVersion $version, Item $item): void
{
    $response = $item->type === ItemType::MultipleChoice ? ['choice' => 0] : ['text' => 'no idea'];

    app(SubmitReview::class)->handle($learner, $cohort, $version->id, $item->id, 0, $response, null, (string) Str::uuid());
}
