<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\UserStoreRole;
use App\Services\EventConsume\EventHandlerInterface;
use App\Services\EventConsume\Handlers\Concerns\ReplicatesUserStoreRoles;
use Illuminate\Support\Facades\DB;

/**
 * auth.v1.assignment.user_role_store.removed
 *
 * Deletes by assignment id and nothing else. pizzasys always sends one.
 *
 * NotificationsPizza's copy carries a fallback that targets (user_id, role_id,
 * store_id) when the id is absent. This table has no role_id to match on, so
 * such a fallback could only guess. A branch that looks like it cleans up and
 * may not is worse than no branch, so this throws instead.
 */
class UserStoreRoleRemovedHandler implements EventHandlerInterface
{
    use ReplicatesUserStoreRoles;

    public function handle(array $event): void
    {
        $assignmentId = $this->asInt(
            data_get($event, 'data.assignment_id')
                ?? data_get($event, 'assignment_id')
                ?? data_get($event, 'data.assignment.id')
                ?? data_get($event, 'assignment.id')
        );

        if ($assignmentId <= 0) {
            throw new \Exception('UserStoreRoleRemovedHandler: missing/invalid assignment_id');
        }

        // Idempotent: a redelivery deletes nothing and succeeds.
        DB::transaction(function () use ($assignmentId) {
            UserStoreRole::query()->whereKey($assignmentId)->delete();
        });
    }
}
