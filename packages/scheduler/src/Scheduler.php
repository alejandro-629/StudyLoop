<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * A deterministic spaced-repetition algorithm: the same state and review
 * always give the same next state. SM-2 is the first implementation; FSRS can
 * follow behind the same interface.
 */
interface Scheduler
{
    /**
     * Stable identifier stored next to each learner state, e.g. "sm2".
     */
    public function algorithm(): string;

    /**
     * Apply one review. Throws InvalidReviewInput when the review is dated
     * before the state's last review.
     */
    public function review(ReviewState $state, Review $review): ReviewState;

    /**
     * Fold a review history, oldest first, into a state starting from a new item.
     *
     * @param  iterable<Review>  $reviews
     */
    public function replay(iterable $reviews): ReviewState;
}
