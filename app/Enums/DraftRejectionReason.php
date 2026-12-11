<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why an instructor rejected a draft. Kept as codes so acceptance can be
 * measured per reason.
 */
enum DraftRejectionReason: string
{
    case FactuallyWrong = 'factually_wrong';
    case Ambiguous = 'ambiguous';
    case Trivial = 'trivial';
    case OffSyllabus = 'off_syllabus';

    public function label(): string
    {
        return match ($this) {
            self::FactuallyWrong => __('Factually wrong'),
            self::Ambiguous => __('Ambiguous'),
            self::Trivial => __('Trivial'),
            self::OffSyllabus => __('Off syllabus'),
        };
    }
}
