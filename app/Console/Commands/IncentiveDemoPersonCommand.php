<?php

namespace App\Console\Commands;

use App\Enums\IncentivePosition;
use App\Models\IncPerson;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Local testing aid: put a real pizzasys account on the incentives people list
 * so its token can record coverages. In real use the list comes from the Data
 * service (data.v1.incentive.person.upserted) and this is never needed.
 */
class IncentiveDemoPersonCommand extends Command
{
    protected $signature = 'incentives:demo-person
                            {user_id : The pizzasys user id (the one your token belongs to)}
                            {name : Display name}
                            {--position=Store Manager : Store Manager | Doubler | Senior}
                            {--shift=3 : 2 or 3 (empty for none)}
                            {--start= : Start date Y-m-d (empty = no start date, may cover)}';

    protected $description = 'Upsert a person into inc_people (local incentives testing)';

    public function handle(): int
    {
        $userId = filter_var($this->argument('user_id'), FILTER_VALIDATE_INT);
        if (! is_int($userId) || $userId <= 0) {
            $this->error('user_id must be a positive integer.');

            return self::FAILURE;
        }

        $position = IncentivePosition::tryFrom((string) $this->option('position'));
        if ($position === null) {
            $this->error('--position must be one of: '.implode(', ', IncentivePosition::values()));

            return self::FAILURE;
        }

        $shift = $this->option('shift');
        $shift = $shift === null || $shift === '' ? null : (int) $shift;
        if ($shift !== null && ! in_array($shift, [2, 3], true)) {
            $this->error('--shift must be 2 or 3.');

            return self::FAILURE;
        }

        $start = $this->option('start');
        if ($start !== null && $start !== '') {
            try {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $start);
            } catch (\Throwable) {
                $parsed = null;
            }
            if (! $parsed || $parsed->format('Y-m-d') !== $start) {
                $this->error('--start must be a date in Y-m-d format.');

                return self::FAILURE;
            }
        } else {
            $start = null;
        }

        $person = IncPerson::query()->updateOrCreate(['user_id' => $userId], [
            'name' => (string) $this->argument('name'),
            'position' => $position,
            'shift' => $shift,
            'start_date' => $start,
            'active' => true,
        ]);

        $this->info(sprintf(
            '%s inc_people #%d: %s (%s, shift %s, start %s, active).',
            $person->wasRecentlyCreated ? 'Created' : 'Updated',
            $person->user_id,
            $person->name,
            $position->value,
            $shift ?? '-',
            $start ?? '-',
        ));

        return self::SUCCESS;
    }
}
