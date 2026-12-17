<?php

declare(strict_types=1);

namespace App\Support\Analytics;

/**
 * One way stored item statistics disagree with the review logs.
 * Codes are listed on {@see ItemStatisticsReconciler}; `field` names the
 * counter for `count_mismatch`. Only ids and codes, never answer content.
 */
final readonly class ReconciliationIssue
{
    public function __construct(
        public int $cohortId,
        public ?int $itemId,
        public ?int $itemVersion,
        public string $code,
        public ?string $field,
    ) {}

    public function describe(): string
    {
        $where = $this->itemId === null
            ? sprintf('cohort %d', $this->cohortId)
            : sprintf('cohort %d, item %d v%d', $this->cohortId, $this->itemId, (int) $this->itemVersion);

        return $this->field === null ? sprintf('%s: %s', $where, $this->code) : sprintf('%s: %s (%s)', $where, $this->code, $this->field);
    }
}
