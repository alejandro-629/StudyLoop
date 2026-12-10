<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

/**
 * Tokens one model call used. Providers report them; the mock writer has
 * no tokenizer, so its numbers are estimates (about four characters per
 * token) and say so.
 */
final class DraftUsage
{
    public function __construct(
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly bool $estimated = false,
    ) {}

    public static function estimate(string $input, string $output): self
    {
        return new self(self::tokensIn($input), self::tokensIn($output), true);
    }

    public function total(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }

    private static function tokensIn(string $text): int
    {
        return (int) ceil(mb_strlen($text, 'UTF-8') / 4);
    }
}
