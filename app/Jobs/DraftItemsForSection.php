<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Ai\ItemDrafts\InvalidDraftOutput;
use App\Ai\ItemDrafts\ItemDrafter;
use App\Enums\DraftFailureReason;
use App\Enums\DraftProblem;
use App\Enums\DraftRunStatus;
use App\Enums\DraftStatus;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Support\Drafts\DraftValidator;
use App\Support\Drafts\NearDuplicates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the drafting model for items from one section and stores every
 * proposal: valid ones as `pending` drafts, the others as `invalid` with
 * the rules they broke. Nothing becomes an item here.
 *
 * Provider errors are retried with backoff; after the last attempt the
 * run fails as `model_unavailable` and instructors write items by hand.
 * Drafts are inserted in the same transaction that completes the run and
 * only while the run is still active, so a retried or duplicated job
 * never stores them twice.
 */
final class DraftItemsForSection implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $runId) {}

    public function handle(ItemDrafter $drafter, DraftValidator $validator): void
    {
        $run = AiDraftRun::query()->find($this->runId);

        if ($run === null || ! $run->status->isActive()) {
            return;
        }

        $run->forceFill([
            'status' => DraftRunStatus::Running,
            'attempts' => $run->attempts + 1,
            'started_at' => $run->started_at ?? now(),
        ])->save();

        $section = SourceSection::query()->find($run->source_section_id);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);
        $course = Course::query()->find($run->course_id);

        if ($section === null || $version === null || $course === null || $version->normalized_text === null
            || $section->text_hash !== $run->section_hash || ! $section->matchesText($version->normalized_text)) {
            $this->finishFailed($run, DraftFailureReason::SectionChanged);

            return;
        }

        $sectionText = $section->verifiedText($version->normalized_text);
        $types = $run->types();

        try {
            // Outside any transaction: the call may take a while and may throw
            // for a retry.
            $response = $drafter->draft($run->provider, $section->heading, $sectionText, $types, $run->requested_count);
        } catch (InvalidDraftOutput) {
            $this->finishFailed($run, DraftFailureReason::InvalidOutput);

            return;
        }

        DB::transaction(function () use ($run, $course, $section, $sectionText, $types, $response, $validator): void {
            $locked = AiDraftRun::query()->whereKey($run->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->status->isActive()) {
                return;
            }

            $duplicates = NearDuplicates::forCourse($course, (float) config('studyloop.ai.near_duplicate_threshold'));
            $valid = 0;

            foreach ($response->items as $position => $candidate) {
                $checked = $position < $locked->requested_count
                    ? $validator->check($course, $section, $sectionText, $types, $candidate, $duplicates)
                    : null;
                $problems = $checked === null ? [['rule' => DraftProblem::TooMany->value, 'message' => DraftProblem::TooMany->label()]] : $checked->problems;
                // A valid draft always has its span; without one it cannot be valid.
                $span = $checked !== null && $checked->isValid() ? $checked->span : null;
                $isValid = $span !== null;
                $prompt = is_array($candidate) && is_string($candidate['prompt'] ?? null) ? $candidate['prompt'] : null;

                $draft = AiItemDraft::query()->create([
                    'run_id' => $locked->id,
                    'course_id' => $course->id,
                    'source_section_id' => $section->id,
                    'position' => $position,
                    'type' => $checked?->type,
                    'payload' => is_array($candidate) ? $candidate : ['value' => $candidate],
                    'span_start' => $span['start'] ?? null,
                    'span_end' => $span['end'] ?? null,
                    'span_hash' => $span['hash'] ?? null,
                    'status' => $isValid ? DraftStatus::Pending : DraftStatus::Invalid,
                    'problems' => $isValid ? null : $problems,
                    'model' => $response->model,
                    'prompt_version' => $locked->prompt_version,
                ]);

                if ($isValid) {
                    $valid++;
                    if ($prompt !== null) {
                        $duplicates->add($prompt, __('draft #:id', ['id' => $draft->id]));
                    }
                } else {
                    // Rule codes only: the payload is course content and stays in the table.
                    Log::info('ai_draft.invalid', ['run' => $locked->id, 'position' => $position, 'rules' => array_column($problems, 'rule')]);
                }
            }

            $locked->forceFill([
                'status' => DraftRunStatus::Completed,
                'model' => $response->model,
                'valid_count' => $valid,
                'invalid_count' => count($response->items) - $valid,
                'finished_at' => now(),
            ])->save();
        });
    }

    /**
     * Called by the queue after the last attempt failed.
     */
    public function failed(?Throwable $exception): void
    {
        $run = AiDraftRun::query()->find($this->runId);

        if ($run !== null && $run->status->isActive()) {
            $this->finishFailed($run, DraftFailureReason::ModelUnavailable);
        }

        Log::warning('ai_draft.run_failed', ['run' => $this->runId, 'exception' => $exception === null ? null : $exception::class]);
    }

    private function finishFailed(AiDraftRun $run, DraftFailureReason $reason): void
    {
        $run->forceFill([
            'status' => DraftRunStatus::Failed,
            'failure_reason' => $reason,
            'finished_at' => now(),
        ])->save();
    }
}
