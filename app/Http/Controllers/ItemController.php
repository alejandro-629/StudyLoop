<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Course;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A course's item bank: staff only (admins, instructors, TAs). Learners
 * see items through published deck versions, never here.
 */
final class ItemController extends Controller
{
    public function index(Request $request, Course $course): View
    {
        Gate::authorize('viewItems', $course);

        $status = ItemStatus::tryFrom((string) $request->query('status'));
        $type = ItemType::tryFrom((string) $request->query('type'));

        return view('items.index', [
            'course' => $course,
            'status' => $status,
            'type' => $type,
            'items' => $course->items()
                ->when($status !== null, fn ($query) => $query->where('status', $status?->value))
                ->when($type !== null, fn ($query) => $query->where('type', $type?->value))
                ->with('sourceSection')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->paginate(25)
                ->withQueryString(),
        ]);
    }
}
