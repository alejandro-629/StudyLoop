<?php

declare(strict_types=1);

namespace App\Actions\Items;

use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Course;
use App\Models\Item;
use App\Models\User;
use App\Support\Items\ItemContentValidator;
use Illuminate\Validation\ValidationException;

/**
 * Adds an item to a course's bank as a draft. Callers authorize
 * (`CoursePolicy::manageItems`) first.
 */
final class CreateItem
{
    public function __construct(private readonly ItemContentValidator $validator) {}

    /**
     * @param  array<string, mixed>  $input  prompt, choices, correct_choice, accepted_answers, source{section_id,start,end}
     * @param  ItemStatus|null  $status  defaults to `in_review` for AI items, `draft` otherwise
     *
     * @throws ValidationException
     */
    public function handle(User $author, Course $course, ItemType $type, array $input, ItemOrigin $origin = ItemOrigin::Manual, ?ItemStatus $status = null): Item
    {
        $content = $this->validator->validate($course, $type, $origin, $input);

        return Item::query()->create([
            ...$content,
            'course_id' => $course->id,
            'status' => $status ?? ($origin === ItemOrigin::Ai ? ItemStatus::InReview : ItemStatus::Draft),
            'origin' => $origin,
            'version' => 1,
            'created_by' => $author->id,
            'updated_by' => $author->id,
        ]);
    }
}
