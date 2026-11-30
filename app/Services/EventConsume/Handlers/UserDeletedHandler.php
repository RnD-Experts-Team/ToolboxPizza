<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\User;
use App\Services\Courses\CourseAssignmentService;
use App\Services\EventConsume\EventHandlerInterface;
use Illuminate\Support\Facades\Log;

class UserDeletedHandler implements EventHandlerInterface
{
    public function __construct(private readonly CourseAssignmentService $courses) {}

    public function handle(array $event): void
    {
        $userId = $this->asInt(
            data_get($event, 'data.user_id')
                ?? data_get($event, 'user_id')
                ?? data_get($event, 'data.user.id')
                ?? data_get($event, 'user.id')
        );

        if ($userId <= 0) {
            throw new \Exception('UserDeletedHandler: missing/invalid user_id');
        }

        // Deliberately keep the row and change nothing.
        //
        // break_entries.user_id and notes.created_by carry authorship, and
        // break_entries cascades on user delete — dropping the row here would
        // silently destroy a user's break history mid-retention-window. We hold
        // no flag to mark them inactive either, because pizzasys owns that
        // decision. Access is unaffected either way:
        // pizzasys stops issuing tokens for a deleted user, and every request
        // here is verified against it, so a lingering row grants nothing.
        //
        // The one thing that DOES change: courses they had not finished are
        // cancelled, so a person who left stops counting as "not started" or
        // "overdue" in every course report. Completed courses stay completed -
        // that is history. Idempotent: a redelivered event finds nothing open.
        $cancelled = $this->courses->cancelOpenEnrollmentsFor($userId);

        Log::info('pizzasys user deleted; keeping the local row for authorship', [
            'user_id' => $userId,
            'exists_locally' => User::query()->whereKey($userId)->exists(),
            'course_enrollments_cancelled' => $cancelled,
        ]);
    }

    private function asInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && ctype_digit($v)) {
            return (int) $v;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }

        return 0;
    }
}
