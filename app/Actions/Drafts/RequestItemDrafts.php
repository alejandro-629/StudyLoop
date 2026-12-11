<?php

declare(strict_types=1);

namespace App\Actions\Drafts;

use App\Ai\ItemDrafts\DraftPrompt;
use App\Ai\ItemDrafts\ItemDrafter;
use App\Enums\DraftRunStatus;
use App\Enums\ItemType;
use App\Enums\MaterialStatus;
use App\Jobs\DraftItemsForSection;
use App\Models\AiDraftRun;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Ai\TokenBudget;
use App\Support\Drafts\LiveDraftUpdates;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Queues item drafting for one section of a course's parsed material.
 * Callers authorize (`CoursePolicy::manageItems`) first. While a run for
 * the same section and prompt version is queued or running, asking again
 * returns that run instead of queueing another. Once the organization's
 * monthly token budget is used up, nothing new is queued.
 */
final class RequestItemDrafts
{
    public function __construct(
        private readonly TokenBudget $budget,
        private readonly LiveDraftUpdates $live,
    ) {}

    /**
     * @param  list<ItemType>  $types
     *
     * @throws ValidationException
     */
    public function handle(User $user, Course $course, int $sectionId, array $types, int $count): AiDraftRun
    {
        $section = SourceSection::query()->find($sectionId);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

        // Sections of other courses look the same as missing ones.
        if ($section === null || $version === null || $version->course_id !== $course->id
            || $version->status !== MaterialStatus::Ready || $version->normalized_text === null) {
            throw ValidationException::withMessages(['section_id' => __('Choose a section of this course’s parsed material.')]);
        }

        if (! $section->matchesText($version->normalized_text)) {
            throw ValidationException::withMessages(['section_id' => __('The section no longer matches its stored hash.')]);
        }

        $types = array_values(array_unique($types, SORT_REGULAR));
        if ($types === []) {
            throw ValidationException::withMessages(['types' => __('Choose at least one item type.')]);
        }

        $max = (int) config('studyloop.ai.max_drafts_per_request');
        if ($count < 1 || $count > $max) {
            throw ValidationException::withMessages(['count' => __('Ask for between 1 and :max drafts.', ['max' => $max])]);
        }

        $provider = (string) config('studyloop.ai.provider');
        if (! in_array($provider, ItemDrafter::PROVIDERS, true)) {
            throw new RuntimeException("Unknown AI_PROVIDER [{$provider}].");
        }

        $prompt = DraftPrompt::current();

        $active = AiDraftRun::query()
            ->where('source_section_id', $section->id)
            ->where('prompt_version', $prompt->version)
            ->whereIn('status', [DraftRunStatus::Queued->value, DraftRunStatus::Running->value])
            ->first();

        if ($active !== null) {
            return $active;
        }

        if ($this->budget->exhausted($course->organization_id)) {
            throw ValidationException::withMessages(['budget' => __('This organization has used its AI token budget for the month. Write items by hand until it resets on :date.', [
                'date' => $this->budget->period()[1]->toDateString(),
            ])]);
        }

        $run = AiDraftRun::query()->create([
            'course_id' => $course->id,
            'source_section_id' => $section->id,
            'requested_by' => $user->id,
            'requested_types' => array_map(fn (ItemType $type): string => $type->value, $types),
            'requested_count' => $count,
            'section_hash' => $section->text_hash,
            'status' => DraftRunStatus::Queued,
            'provider' => $provider,
            'prompt_version' => $prompt->version,
            'prompt_sha256' => $prompt->sha256,
        ]);

        $this->live->runUpdated($run);
        DraftItemsForSection::dispatch($run->id)->afterCommit();

        return $run;
    }
}
