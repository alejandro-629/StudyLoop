<?php

declare(strict_types=1);

namespace App\Support\Explanations;

use App\Enums\ExplanationProblem;

/**
 * The verdict on one model answer. A usable explanation carries the
 * quote's offset inside the passage (code points), found by us.
 */
final class CheckedExplanation
{
    /**
     * @param  list<ExplanationProblem>  $problems
     */
    private function __construct(
        public readonly bool $covered,
        public readonly array $problems,
        public readonly ?string $explanation = null,
        public readonly ?string $quote = null,
        public readonly ?int $quoteOffset = null,
    ) {}

    public static function usable(string $explanation, string $quote, int $quoteOffset): self
    {
        return new self(true, [], $explanation, $quote, $quoteOffset);
    }

    public static function notCovered(): self
    {
        return new self(false, []);
    }

    /**
     * @param  list<ExplanationProblem>  $problems
     */
    public static function invalid(array $problems): self
    {
        return new self(false, $problems);
    }

    public function isInvalid(): bool
    {
        return $this->problems !== [];
    }

    public function isUsable(): bool
    {
        return $this->covered && $this->problems === [];
    }

    /**
     * @return list<string>
     */
    public function problemCodes(): array
    {
        return array_map(fn (ExplanationProblem $problem): string => $problem->value, $this->problems);
    }
}
