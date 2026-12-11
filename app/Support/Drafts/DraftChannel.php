<?php

declare(strict_types=1);

namespace App\Support\Drafts;

use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The presence channel of a course's draft workbench. Drafts belong to a
 * course, so the channel is per course and admits exactly the people who
 * may open the workbench (`CoursePolicy::viewItems`: org admins and the
 * course's instructors and TAs, from their cohort roles). Learners and
 * anyone outside the organization are refused.
 *
 * Messages on it carry ids, statuses and counts only — never draft or
 * material text — so a listener learns nothing the workbench would not
 * show them anyway.
 */
final class DraftChannel
{
    public const PATTERN = 'course.{course}.drafts';

    public static function name(int $courseId): string
    {
        return "course.{$courseId}.drafts";
    }

    /**
     * Presence data shared with the other reviewers, or false to refuse.
     *
     * @return array{id: int, name: string, canDecide: bool}|false
     */
    public static function member(User $user, Course $course): array|false
    {
        if (Gate::forUser($user)->denies('viewItems', $course)) {
            return false;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'canDecide' => Gate::forUser($user)->allows('manageItems', $course),
        ];
    }
}
