<?php

declare(strict_types=1);

namespace App\Support\Jobs;

use App\Enums\DraftRunStatus;
use App\Enums\MaterialStatus;
use App\Models\AiDraftRun;
use App\Models\Course;
use App\Models\MaterialVersion;
use Carbon\CarbonInterface;

/**
 * Background work of one course, newest first: material parsing (the
 * `parsing` queue) and AI drafting runs (the `ai` queue). A job still
 * waiting or running after `studyloop.queues.stale_after_minutes` is
 * flagged as stale, which usually means no worker is serving its queue.
 */
final class CourseJobStatus
{
    public const LIMIT = 25;

    /**
     * @return list<JobStatusRow>
     */
    public function parsing(Course $course): array
    {
        $versions = MaterialVersion::query()
            ->with('material:id,course_id,title')
            ->whereHas('material', fn ($query) => $query->where('course_id', $course->id))
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        return $versions->map(function (MaterialVersion $version) use ($course): JobStatusRow {
            $state = match ($version->status) {
                MaterialStatus::Pending => JobState::Waiting,
                MaterialStatus::Ready => JobState::Done,
                MaterialStatus::Failed => JobState::Failed,
            };

            return new JobStatusRow(
                kind: 'parsing',
                subject: __(':title, version :number', ['title' => $version->material->title, 'number' => $version->version]),
                state: $state,
                stateLabel: $state === JobState::Waiting ? __('Waiting or parsing') : $state->label(),
                failure: $version->failure_reason?->label(),
                outcome: $state === JobState::Done ? trans_choice(':count character|:count characters', (int) $version->character_count) : null,
                attempts: 0,
                queuedAt: $version->created_at,
                finishedAt: $version->parsed_at,
                stale: $this->isStale($state, $version->created_at),
                url: route('materials.versions.show', [$course, $version->material, $version]),
            );
        })->all();
    }

    /**
     * @return list<JobStatusRow>
     */
    public function drafting(Course $course): array
    {
        $runs = AiDraftRun::query()
            ->with('sourceSection:id,heading')
            ->where('course_id', $course->id)
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        return $runs->map(function (AiDraftRun $run) use ($course): JobStatusRow {
            $state = match ($run->status) {
                DraftRunStatus::Queued => JobState::Waiting,
                DraftRunStatus::Running => JobState::Running,
                DraftRunStatus::Completed => JobState::Done,
                DraftRunStatus::Failed => JobState::Failed,
            };

            return new JobStatusRow(
                kind: 'drafting',
                subject: $run->sourceSection->heading ?? __('Untitled section'),
                state: $state,
                stateLabel: $state->label(),
                failure: $run->failure_reason?->label(),
                outcome: $state === JobState::Done
                    ? __(':valid valid, :invalid invalid', ['valid' => $run->valid_count, 'invalid' => $run->invalid_count])
                    : null,
                attempts: $run->attempts,
                queuedAt: $run->created_at,
                finishedAt: $run->finished_at,
                stale: $this->isStale($state, $run->created_at),
                url: route('drafts.index', $course),
            );
        })->all();
    }

    /**
     * @param  list<JobStatusRow>  $rows
     * @return array<string, int>
     */
    public static function counts(array $rows): array
    {
        $counts = ['waiting' => 0, 'running' => 0, 'failed' => 0, 'stale' => 0];

        foreach ($rows as $row) {
            if ($row->state === JobState::Waiting || $row->state === JobState::Running || $row->state === JobState::Failed) {
                $counts[$row->state->value]++;
            }
            if ($row->stale) {
                $counts['stale']++;
            }
        }

        return $counts;
    }

    private function isStale(JobState $state, ?CarbonInterface $queuedAt): bool
    {
        $minutes = max(1, (int) config('studyloop.queues.stale_after_minutes'));

        return $state->isActive() && $queuedAt !== null && $queuedAt->lte(now()->subMinutes($minutes));
    }
}
