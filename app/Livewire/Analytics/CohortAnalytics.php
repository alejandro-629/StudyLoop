<?php

declare(strict_types=1);

namespace App\Livewire\Analytics;

use App\Models\Cohort;
use App\Support\Analytics\CohortAnalyticsReport;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Cohort analytics for staff: item difficulty and discrimination from
 * the nightly rollup, a written summary and a difficulty chart. Groups
 * below the minimum size are listed as suppressed with no figures.
 */
#[Layout('components.layouts.app')]
final class CohortAnalytics extends Component
{
    public Cohort $cohort;

    #[Url(as: 'show')]
    public string $show = 'all';

    public function mount(Cohort $cohort): void
    {
        Gate::authorize('viewAnalytics', $cohort);

        $this->cohort = $cohort;
        if (! in_array($this->show, ['all', 'attention'], true)) {
            $this->show = 'all';
        }
    }

    public function render(CohortAnalyticsReport $report): View
    {
        // Re-checked on every request: a role removed meanwhile stops the page.
        Gate::authorize('viewAnalytics', $this->cohort);

        return view('livewire.analytics.cohort-analytics', $report->for($this->cohort, $this->show === 'attention'))
            ->title(__('Analytics'));
    }
}
