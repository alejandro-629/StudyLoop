<?php

declare(strict_types=1);

namespace App\Actions\Drafts;

use App\Actions\Items\CreateItem;
use App\Enums\DraftStatus;
use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\Item;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Drafts\LiveDraftUpdates;
use App\Support\Items\ItemContentValidator;
use App\Support\Materials\TextHash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An instructor accepts a pending draft, as proposed or with edits to
 * the prompt, choices, answer key or accepted answers. The cited passage
 * cannot be edited and must still read the text it was drafted from.
 * The result is an AI-origin item in `draft` status: it still has to be
 * published in a deck before learners see it. Callers authorize
 * (`CoursePolicy::manageItems`) first.
 */
final class AcceptItemDraft
{
    public const EDITABLE = ['prompt', 'choices', 'correct_choice', 'accepted_answers'];

    public function __construct(
        private readonly CreateItem $create,
        private readonly ItemContentValidator $validator,
        private readonly LiveDraftUpdates $live,
    ) {}

    /**
     * @param  array<string, mixed>|null  $edits  any of {@see self::EDITABLE}
     *
     * @throws DraftAlreadyDecided
     * @throws DraftSourceChanged
     * @throws ValidationException
     */
    public function handle(User $reviewer, AiItemDraft $draft, ?array $edits = null): Item
    {
        $item = DB::transaction(function () use ($reviewer, $draft, $edits): Item {
            $locked = AiItemDraft::query()->whereKey($draft->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== DraftStatus::Pending || $locked->type === null) {
                throw new DraftAlreadyDecided;
            }

            if (! self::sourceIntact($locked)) {
                throw new DraftSourceChanged;
            }

            $course = Course::query()->findOrFail($locked->course_id);
            $source = ['section_id' => $locked->source_section_id, 'start' => $locked->span_start, 'end' => $locked->span_end];
            $proposed = [...array_intersect_key($locked->payload, array_flip(self::EDITABLE)), 'source' => $source];
            $final = [...$proposed, ...array_intersect_key($edits ?? [], array_flip(self::EDITABLE))];

            $item = $this->create->handle($reviewer, $course, $locked->type, $final, ItemOrigin::Ai, ItemStatus::Draft);

            // Compare what would be stored, so whitespace-only edits do not count.
            $original = $this->validator->validate($course, $locked->type, ItemOrigin::Ai, $proposed);
            $edited = [$original['prompt'], $original['choices'], $original['answer']] !== [$item->prompt, $item->choices, $item->answer];

            $locked->forceFill([
                'status' => DraftStatus::Accepted,
                'item_id' => $item->id,
                'edited' => $edited,
                'decided_by' => $reviewer->id,
                'decided_at' => now(),
            ])->save();

            return $item;
        });

        $this->live->decided($draft->refresh());

        return $item;
    }

    public static function sourceIntact(AiItemDraft $draft): bool
    {
        $section = SourceSection::query()->find($draft->source_section_id);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

        if ($section === null || $version?->normalized_text === null || $draft->span_start === null || $draft->span_end === null || $draft->span_hash === null
            || ! $section->matchesText($version->normalized_text)) {
            return false;
        }

        $span = mb_substr($version->normalized_text, $draft->span_start, $draft->span_end - $draft->span_start, 'UTF-8');

        return hash_equals($draft->span_hash, TextHash::of($span));
    }
}
