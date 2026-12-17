<?php

namespace App\Services\EventConsume\Handlers;

use App\Enums\IncentivePosition;
use App\Models\IncPerson;
use App\Services\EventConsume\EventHandlerInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `data.v1.incentive.person.upserted` - a full snapshot of one person on the
 * Data service's incentives list:
 *   {user_id, name, position, shift, start_date, active}
 *
 * Upsert on user_id. A malformed snapshot throws, so JetStreamConsumer retries
 * and finally parks it rather than writing half a person.
 */
class IncentivePersonUpsertedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $p = is_array(data_get($event, 'data')) ? data_get($event, 'data') : $event;
        if (is_array(data_get($p, 'person'))) {
            $p = data_get($p, 'person');
        }

        $userId = filter_var(data_get($p, 'user_id'), FILTER_VALIDATE_INT);
        if (! is_int($userId) || $userId <= 0) {
            throw new \Exception('IncentivePersonUpsertedHandler: missing/invalid user_id');
        }

        $name = trim((string) data_get($p, 'name', ''));
        if ($name === '') {
            throw new \Exception("IncentivePersonUpsertedHandler: person {$userId} has no name");
        }

        $position = IncentivePosition::tryFrom((string) data_get($p, 'position'));
        if ($position === null) {
            throw new \Exception("IncentivePersonUpsertedHandler: person {$userId} has an unknown position");
        }

        $shift = data_get($p, 'shift');
        $shift = $shift === null || $shift === '' ? null : (int) $shift;

        $start = data_get($p, 'start_date');
        $start = is_string($start) && trim($start) !== ''
            ? CarbonImmutable::parse($start)->format('Y-m-d')
            : null;

        $active = filter_var(data_get($p, 'active', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;

        DB::transaction(function () use ($userId, $name, $position, $shift, $start, $active) {
            IncPerson::query()->updateOrCreate(['user_id' => $userId], [
                'name' => $name,
                'position' => $position,
                'shift' => $shift,
                'start_date' => $start,
                'active' => $active,
            ]);
        });
    }
}
