<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\CohortInvitationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeckController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\OrganizationController;
use App\Livewire\Analytics\CohortAnalytics;
use App\Livewire\Auth\Login;
use App\Livewire\Decks\DeckBuilder;
use App\Livewire\Disputes\DisputeQueue;
use App\Livewire\Drafts\DraftWorkbench;
use App\Livewire\Items\ItemEditor;
use App\Livewire\Jobs\CourseJobs;
use App\Livewire\Reviews\ReviewSession;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

// Every Livewire action goes through this one endpoint; the `livewire`
// limiter (AppServiceProvider) caps requests per user or address.
Livewire::setUpdateRoute(fn (array $handle) => Route::post('/livewire/update', $handle)
    ->middleware(['web', 'throttle:livewire']));

Route::view('/', 'welcome')->name('home');

Route::get('/health', HealthController::class)->name('health');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', Login::class)->name('login');
});

// Invitation links work signed in or out; the signature covers the path,
// the invitation id and the expiry (see App\Support\InvitationLinks).
Route::middleware('signed:relative')->group(function (): void {
    Route::get('/invitations/{invitation}', [InvitationController::class, 'show'])
        ->name('invitations.show');
    Route::post('/invitations/{invitation}/accept', [InvitationController::class, 'accept'])
        ->middleware('throttle:10,1')
        ->name('invitations.accept');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', LogoutController::class)->name('logout');

    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/organizations/{organization:slug}', [OrganizationController::class, 'show'])
        ->name('organizations.show');

    Route::scopeBindings()->group(function (): void {
        Route::get('/cohorts/{cohort}/invitations', [CohortInvitationController::class, 'index'])
            ->name('cohorts.invitations.index');
        Route::post('/cohorts/{cohort}/invitations', [CohortInvitationController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('cohorts.invitations.store');
        Route::delete('/cohorts/{cohort}/invitations/{invitation}', [CohortInvitationController::class, 'destroy'])
            ->name('cohorts.invitations.destroy');

        Route::get('/courses/{course}/materials', [MaterialController::class, 'index'])
            ->name('materials.index');
        Route::post('/courses/{course}/materials', [MaterialController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('materials.store');
        Route::get('/courses/{course}/materials/{material}/versions/{version:version}', [MaterialController::class, 'show'])
            ->name('materials.versions.show');
        Route::get('/courses/{course}/materials/{material}/versions/{version:version}/sections', [MaterialController::class, 'sections'])
            ->name('materials.versions.sections');

        Route::get('/courses/{course}/items', [ItemController::class, 'index'])
            ->name('items.index');
        Route::get('/courses/{course}/items/create', ItemEditor::class)
            ->name('items.create');
        Route::get('/courses/{course}/items/{item}/edit', ItemEditor::class)
            ->name('items.edit');

        Route::get('/courses/{course}/drafts', DraftWorkbench::class)
            ->name('drafts.index');

        Route::get('/courses/{course}/jobs', CourseJobs::class)
            ->name('jobs.index');

        Route::get('/cohorts/{cohort}/decks', [DeckController::class, 'index'])
            ->name('decks.index');
        Route::post('/cohorts/{cohort}/decks', [DeckController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('decks.store');
        Route::get('/cohorts/{cohort}/decks/{deck}', DeckBuilder::class)
            ->name('decks.show');

        Route::get('/cohorts/{cohort}/review', ReviewSession::class)
            ->name('reviews.session');

        Route::get('/cohorts/{cohort}/disputes', DisputeQueue::class)
            ->name('disputes.index');

        Route::get('/cohorts/{cohort}/analytics', CohortAnalytics::class)
            ->name('analytics.index');
    });
});
