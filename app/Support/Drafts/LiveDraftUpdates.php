<?php

declare(strict_types=1);

namespace App\Support\Drafts;

use App\Events\DraftDecided;
use App\Events\DraftRunUpdated;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes draft activity to the workbench's presence channel. Live updates
 * are a convenience: the workbench still polls while a run is active and
 * every decision is re-checked under a row lock, so a broadcast that
 * fails (Reverb down, network error) is logged by class name and dropped
 * instead of failing the drafting job or the reviewer's request.
 *
 * Callers send after their transaction has committed.
 */
final class LiveDraftUpdates
{
    public function runUpdated(AiDraftRun $run): void
    {
        $this->send(DraftRunUpdated::fromRun($run));
    }

    public function decided(AiItemDraft $draft): void
    {
        $this->send(DraftDecided::fromDraft($draft));
    }

    private function send(DraftRunUpdated|DraftDecided $event): void
    {
        try {
            event($event);
        } catch (Throwable $error) {
            Log::warning('realtime.broadcast_failed', ['event' => $event::class, 'exception' => $error::class]);
        }
    }
}
