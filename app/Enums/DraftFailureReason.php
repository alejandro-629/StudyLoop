<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a whole drafting run produced nothing. Individual drafts that break
 * a rule are stored as `invalid` instead (see {@see DraftProblem}).
 */
enum DraftFailureReason: string
{
    case ModelUnavailable = 'model_unavailable';
    case InvalidOutput = 'invalid_output';
    case SectionChanged = 'section_changed';
    case BudgetExhausted = 'budget_exhausted';

    public function label(): string
    {
        return match ($this) {
            self::ModelUnavailable => __('The drafting model could not be reached. Write items by hand or try again later.'),
            self::InvalidOutput => __('The model answered in an unexpected format, so nothing was kept.'),
            self::SectionChanged => __('The section no longer matches its stored hash, so it was not sent.'),
            self::BudgetExhausted => __('This organization has used its AI token budget for the month. Write items by hand until it resets.'),
        };
    }
}
