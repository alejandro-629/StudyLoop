<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Analytics\ItemStatisticsCalculator;
use App\Support\Analytics\ItemStatisticsReconciler;
use App\Support\CurrentOrganization;
use App\Support\Materials\MaterialParser;
use App\Support\Materials\PdfTextExtractor;
use App\Support\Materials\Sectionizer;
use App\Support\Materials\TextNormalizer;
use App\Support\Reviews\SchedulerRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use StudyLoop\Scheduler\Scheduler;

final class AppServiceProvider extends ServiceProvider
{
    public const QUEUE_JOB_CONTEXT = 'queue_job';

    public function register(): void
    {
        $this->app->scoped(CurrentOrganization::class);

        // STUDYLOOP_SCHEDULER picks the algorithm for cards reviewed for the
        // first time; stored cards keep theirs (see SchedulerRegistry).
        $this->app->bind(SchedulerRegistry::class, fn (): SchedulerRegistry => new SchedulerRegistry(
            (string) config('studyloop.scheduler.algorithm'),
        ));
        $this->app->bind(Scheduler::class, fn ($app): Scheduler => $app->make(SchedulerRegistry::class)->default());

        $this->app->bind(ItemStatisticsCalculator::class, fn (): ItemStatisticsCalculator => new ItemStatisticsCalculator(
            max(2, (int) config('studyloop.analytics.minimum_group')),
        ));

        $this->app->bind(ItemStatisticsReconciler::class, fn (): ItemStatisticsReconciler => new ItemStatisticsReconciler(
            max(2, (int) config('studyloop.analytics.minimum_group')),
        ));

        $this->app->bind(MaterialParser::class, fn (): MaterialParser => new MaterialParser(
            new TextNormalizer,
            new Sectionizer(max(1, (int) config('studyloop.materials.max_section_characters'))),
            new PdfTextExtractor(max(1, (int) config('studyloop.materials.max_pdf_pages'))),
            max(1, (int) config('studyloop.materials.max_text_characters')),
        ));
    }

    public function boot(): void
    {
        // Lazy loading, silently discarded attributes and missing attributes
        // throw outside production so N+1 queries and mass-assignment slips
        // surface in tests instead of in a learner's session. Every model
        // lists $fillable explicitly; nothing is unguarded globally.
        Model::shouldBeStrict(! $this->app->isProduction());

        DB::prohibitDestructiveCommands($this->app->isProduction());

        $this->addQueueJobToLogContext();
        $this->trustLoadBalancer();
        $this->defineRateLimits();
    }

    /**
     * `throttle:livewire` on the Livewire update endpoint: a coarse cap per
     * signed-in user (per address for guests) on every component action.
     * Costly actions have their own, tighter limits (ActionThrottle).
     */
    private function defineRateLimits(): void
    {
        RateLimiter::for('livewire', function (Request $request): Limit {
            $perMinute = (int) config('studyloop.security.rate_limits.livewire_requests_per_minute');
            if ($perMinute <= 0) {
                return Limit::none();
            }
            $user = $request->user();

            return Limit::perMinute($perMinute)->by($user === null ? 'ip:'.$request->ip() : 'user:'.$user->getAuthIdentifier());
        });
    }

    /**
     * Behind a TLS-terminating load balancer (staging, production) generated
     * URLs, redirects and Secure cookies must follow X-Forwarded-Proto.
     */
    private function trustLoadBalancer(): void
    {
        $setting = config('studyloop.trusted_proxies');

        if (! is_string($setting) || trim($setting) === '') {
            return;
        }

        TrustProxies::at(trim($setting) === '*'
            ? '*'
            : array_values(array_filter(array_map(trim(...), explode(',', $setting)), fn (string $proxy): bool => $proxy !== '')));
    }

    /**
     * Log lines written while a job runs name the job, its queue and the
     * attempt. The request ID comes along on its own: Laravel restores the
     * dispatching request's context before this listener runs.
     */
    private function addQueueJobToLogContext(): void
    {
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            Context::add(self::QUEUE_JOB_CONTEXT, [
                'name' => $event->job->resolveName(),
                'queue' => $event->job->getQueue(),
                'attempt' => $event->job->attempts(),
            ]);
        });

        $forget = fn () => Context::forget(self::QUEUE_JOB_CONTEXT);
        Event::listen(JobProcessed::class, $forget);
        Event::listen(JobFailed::class, $forget);
    }
}
