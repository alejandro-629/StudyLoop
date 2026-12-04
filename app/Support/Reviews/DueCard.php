<?php

declare(strict_types=1);

namespace App\Support\Reviews;

final readonly class DueCard
{
    /**
     * @param  array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null}  $item  learner view: no answer key, gaps masked
     */
    public function __construct(
        public int $deckVersionId,
        public string $deckTitle,
        public array $item,
        public int $stateVersion,
        public ?string $dueOn,
    ) {}

    public function isNew(): bool
    {
        return $this->stateVersion === 0;
    }
}
