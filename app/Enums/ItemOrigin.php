<?php

declare(strict_types=1);

namespace App\Enums;

enum ItemOrigin: string
{
    case Manual = 'manual';
    case Ai = 'ai';

    /**
     * AI-drafted items must always cite the passage they came from;
     * manually written items may cite one.
     */
    public function requiresSource(): bool
    {
        return $this === self::Ai;
    }
}
