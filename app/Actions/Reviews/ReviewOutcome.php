<?php

declare(strict_types=1);

namespace App\Actions\Reviews;

use App\Models\ReviewLog;

final readonly class ReviewOutcome
{
    /**
     * @param  list<string>  $expected  the answer to show as feedback
     * @param  bool  $replayed  true when the idempotency key had already been used for this exact answer
     */
    public function __construct(
        public ReviewLog $log,
        public array $expected,
        public bool $replayed,
    ) {}

    public function correct(): bool
    {
        return $this->log->correct;
    }

    public function dueOn(): string
    {
        return $this->log->due_on->format('Y-m-d');
    }

    /**
     * The card's state version after this answer.
     */
    public function stateVersion(): int
    {
        return $this->log->state_version + 1;
    }
}
