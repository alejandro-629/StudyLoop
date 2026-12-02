<?php

declare(strict_types=1);

namespace App\Actions\Decks;

use App\Models\Cohort;
use App\Models\Deck;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Creates an empty deck for a cohort. Callers authorize
 * (`CohortPolicy::manageDecks`) first.
 */
final class CreateDeck
{
    /**
     * @throws ValidationException
     */
    public function handle(User $author, Cohort $cohort, string $title): Deck
    {
        $title = trim($title);

        if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
            throw ValidationException::withMessages(['title' => __('Give the deck a title of up to 120 characters.')]);
        }

        if (Deck::query()->where('cohort_id', $cohort->id)->where('title', $title)->exists()) {
            throw $this->taken();
        }

        try {
            return Deck::query()->create([
                'cohort_id' => $cohort->id,
                'course_id' => $cohort->course_id,
                'title' => $title,
                'created_by' => $author->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->taken();
        }
    }

    private function taken(): ValidationException
    {
        return ValidationException::withMessages(['title' => __('This cohort already has a deck with that title.')]);
    }
}
