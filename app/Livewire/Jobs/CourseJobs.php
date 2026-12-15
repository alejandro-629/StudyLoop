<?php

declare(strict_types=1);

namespace App\Livewire\Jobs;

use App\Models\Course;
use App\Support\Jobs\CourseJobStatus;
use App\Support\Jobs\JobStatusRow;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Job status for one course: material parsing and AI drafting runs with
 * their state, failure reason and attempts. Staff who may read the
 * course material (org admins, instructors, TAs) see it; learners never
 * do. The page polls while any job is waiting or running.
 */
#[Layout('components.layouts.app')]
final class CourseJobs extends Component
{
    public Course $course;

    public function mount(Course $course): void
    {
        Gate::authorize('viewMaterials', $course);

        $this->course = $course;
    }

    public function render(CourseJobStatus $status): View
    {
        // Re-checked on every poll: a role removed meanwhile stops the page.
        Gate::authorize('viewMaterials', $this->course);

        $parsing = $status->parsing($this->course);
        $drafting = $status->drafting($this->course);
        $all = [...$parsing, ...$drafting];

        return view('livewire.jobs.course-jobs', [
            'parsing' => $parsing,
            'drafting' => $drafting,
            'counts' => CourseJobStatus::counts($all),
            'polling' => array_filter($all, fn (JobStatusRow $row): bool => $row->state->isActive()) !== [],
            'staleAfter' => max(1, (int) config('studyloop.queues.stale_after_minutes')),
        ])->title(__('Background jobs'));
    }
}
