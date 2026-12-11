<?php

declare(strict_types=1);

use App\Models\Course;
use App\Models\User;
use App\Support\Drafts\DraftChannel;
use Illuminate\Support\Facades\Broadcast;

// Presence channel of a course's AI draft workbench (see DraftChannel).
Broadcast::channel(DraftChannel::PATTERN, fn (User $user, Course $course): array|false => DraftChannel::member($user, $course));
