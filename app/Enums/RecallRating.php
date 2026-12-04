<?php

declare(strict_types=1);

namespace App\Enums;

use StudyLoop\Scheduler\Grade;

/**
 * How easily a learner recalled an answer that was graded correct. Only
 * correct answers are rated; a wrong answer's grade comes from grading.
 */
enum RecallRating: string
{
    case Hard = 'hard';
    case Good = 'good';
    case Easy = 'easy';

    public function grade(): Grade
    {
        return match ($this) {
            self::Hard => Grade::CorrectWithDifficulty,
            self::Good => Grade::CorrectAfterHesitation,
            self::Easy => Grade::Perfect,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Hard => __('Hard'),
            self::Good => __('Good'),
            self::Easy => __('Easy'),
        };
    }
}
