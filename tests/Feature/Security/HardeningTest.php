<?php

declare(strict_types=1);

use App\Livewire\Drafts\DraftWorkbench;
use App\Livewire\Reviews\ReviewSession;
use App\Models\AiDraftRun;
use App\Models\AiExplanation;
use App\Models\Dispute;
use App\Support\Security\ActionThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;

require_once __DIR__.'/../Explanations/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-17 15:00:00', 'UTC'));
    config(['studyloop.ai.provider' => 'mock', 'studyloop.ai.monthly_token_budget' => 100_000]);
});

afterEach(function (): void {
    @unlink(public_path('hot'));
});

/**
 * The nonce in the page's Content-Security-Policy header.
 */
function policyNonce(string $policy): string
{
    expect(preg_match("/'nonce-([^']+)'/", $policy, $match))->toBe(1);

    return $match[1];
}

it('sends a nonce-based CSP that the page’s Livewire tags carry', function (): void {
    $response = $this->get('/login')->assertOk();

    $policy = (string) $response->headers->get('Content-Security-Policy');
    $nonce = policyNonce($policy);

    expect($policy)->toContain("script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'")
        ->and($policy)->toContain("object-src 'none'")
        ->and($policy)->not->toContain('upgrade-insecure-requests')
        ->and($response->getContent())->toContain("nonce=\"{$nonce}\"");

    // Every script and style element on the page carries it.
    preg_match_all('/<(?:script|style)\b[^>]*>/', (string) $response->getContent(), $tags);
    expect($tags[0])->not->toBeEmpty();
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain("nonce=\"{$nonce}\"");
    }

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');

    // Every page gets a new nonce.
    expect(policyNonce((string) $this->get('/login')->headers->get('Content-Security-Policy')))->not->toBe($nonce);
});

it('adds HSTS and upgrade-insecure-requests over https', function (): void {
    $response = $this->get('https://localhost/login')->assertOk();

    $response->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    expect((string) $response->headers->get('Content-Security-Policy'))->toContain('upgrade-insecure-requests');
});

it('can report instead of enforcing, or send no policy at all', function (): void {
    config(['studyloop.security.csp.mode' => 'report-only', 'studyloop.security.csp.report_uri' => 'https://reports.example.org/csp']);
    $this->get('/login')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('Content-Security-Policy-Report-Only');

    config(['studyloop.security.csp.mode' => 'off']);
    $this->get('/login')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('sends no CSP on JSON responses but keeps the other headers', function (): void {
    $this->getJson('/health')
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('allows the live-update socket and, while it runs, the Vite dev server', function (): void {
    config(['studyloop.security.csp.connect_src' => 'ws://localhost:8080']);
    file_put_contents(public_path('hot'), 'http://localhost:5173');

    $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');

    expect(Vite::isRunningHot())->toBeTrue()
        ->and($policy)->toContain("connect-src 'self' ws://localhost:8080 http://localhost:5173 ws://localhost:5173")
        ->and($policy)->toMatch('/script-src [^;]* http:\\/\\/localhost:5173/');
});

it('throttles every Livewire request per user', function (): void {
    $route = Route::getRoutes()->getByName('livewire.update');

    expect($route)->not->toBeNull()
        ->and($route?->uri())->toBe('livewire/update')
        ->and($route?->gatherMiddleware())->toContain('throttle:livewire');

    config(['studyloop.security.rate_limits.livewire_requests_per_minute' => 2]);
    ['learner' => $learner, 'ta' => $ta] = cohortWithStaff();

    $statuses = [];
    foreach (range(1, 3) as $attempt) {
        $statuses[] = $this->actingAs($learner)->postJson('/livewire/update', ['components' => []])->status();
    }
    expect($statuses[0])->not->toBe(429)
        ->and($statuses[1])->not->toBe(429)
        ->and($statuses[2])->toBe(429);

    // Another user has their own allowance.
    expect($this->actingAs($ta)->postJson('/livewire/update', ['components' => []])->status())->not->toBe(429);
});

it('limits drafting requests per user before anything is queued', function (): void {
    config(['studyloop.security.rate_limits.draft_requests_per_minute' => 1]);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    $workbench = Livewire::actingAs($instructor)->test(DraftWorkbench::class, ['course' => $course])
        ->call('requestDrafts')
        ->assertHasErrors('section_id')
        ->call('requestDrafts')
        ->assertHasErrors('budget')
        ->assertSee('Too many drafting requests. Try again in');

    expect(AiDraftRun::query()->count())->toBe(0);

    $this->travel(61)->seconds();
    $workbench->call('requestDrafts')->assertHasErrors('section_id')->assertHasNoErrors('budget');
});

it('limits explanation requests per learner', function (): void {
    config(['studyloop.security.rate_limits.explanations_per_minute' => 1]);
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    explainableDeck($instructor, $cohort);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('text', 'no-cache')
        ->call('check')
        ->call('why')
        ->assertHasNoErrors()
        ->call('why')
        ->assertHasErrors('why')
        ->assertSee('Too many explanation requests.');

    expect(AiExplanation::query()->count())->toBe(1);
});

it('limits disputes per learner per hour', function (): void {
    config(['studyloop.security.rate_limits.disputes_per_hour' => 1]);
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    explainableDeck($instructor, $cohort);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('text', 'no-cache')
        ->call('check')
        ->call('startDispute')
        ->set('disputeReason', 'other')
        ->call('dispute')
        ->assertHasErrors('disputeNote')
        ->set('disputeNote', 'The span says no-store.')
        ->call('dispute')
        ->assertHasErrors('dispute')
        ->assertSee('Too many disputes in the last hour. Try again in 60 minutes.');

    expect(Dispute::query()->count())->toBe(0);
});

it('turns a limit off with 0 and refuses unknown names', function (): void {
    config(['studyloop.security.rate_limits.disputes_per_hour' => 0]);
    ['learner' => $learner] = cohortWithStaff();
    $throttle = app(ActionThrottle::class);

    foreach (range(1, 50) as $attempt) {
        expect($throttle->attempt('disputes', $learner))->toBeNull();
    }

    expect(fn () => $throttle->attempt('uploads', $learner))->toThrow(InvalidArgumentException::class);
});
