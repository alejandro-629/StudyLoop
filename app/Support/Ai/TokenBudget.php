<?php

declare(strict_types=1);

namespace App\Support\Ai;

use App\Models\AiUsageRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/**
 * Each organization's monthly AI token allowance
 * (`studyloop.ai.monthly_token_budget`), counted from the usage records
 * of the current calendar month in UTC. A call starts only while the
 * month's usage is below the budget; the call that crosses it still
 * finishes and is recorded, so usage can end above the budget by at most
 * the calls already in flight.
 */
final class TokenBudget
{
    public function limit(): int
    {
        return max(0, (int) config('studyloop.ai.monthly_token_budget'));
    }

    public function usedThisMonth(int $organizationId): int
    {
        $sum = AiUsageRecord::query()
            ->where('organization_id', $organizationId)
            ->where('created_at', '>=', $this->monthStart())
            ->selectRaw('COALESCE(SUM(input_tokens + output_tokens), 0) AS used')
            ->value('used');

        return (int) $sum;
    }

    public function remaining(int $organizationId): int
    {
        return max(0, $this->limit() - $this->usedThisMonth($organizationId));
    }

    public function exhausted(int $organizationId): bool
    {
        return $this->remaining($organizationId) === 0;
    }

    /**
     * When the current budget month started and when the next starts (UTC).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function period(): array
    {
        $start = $this->monthStart();

        return [$start, $start->addMonthNoOverflow()];
    }

    private function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::instance(Date::now())->utc()->startOfMonth();
    }
}
