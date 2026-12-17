<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\IncPublishedWeek;
use App\Services\EventConsume\EventHandlerInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * `data.v1.incentive.week.published` - one store's published weekly card:
 *   {week_start, store_id, version, score, label,
 *    lines: [{metric, label, goal, actual, points, max, lost}, ...],
 *    closing: {online, store, penalty}}
 *
 * Re-sent with a higher version when the specialist edits after publishing.
 * Upsert on (week_start, store_id) keeping the HIGHER version: an older or
 * redelivered one is ignored. A malformed card throws, so JetStreamConsumer
 * retries and finally parks it.
 */
class IncentiveWeekPublishedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $w = is_array(data_get($event, 'data')) ? data_get($event, 'data') : $event;

        $weekStart = (string) data_get($w, 'week_start', '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}/', $weekStart)) {
            throw new \Exception('IncentiveWeekPublishedHandler: missing/invalid week_start');
        }
        $weekStart = CarbonImmutable::parse(substr($weekStart, 0, 10))->format('Y-m-d');

        $storeId = trim((string) data_get($w, 'store_id', ''));
        if ($storeId === '') {
            throw new \Exception("IncentiveWeekPublishedHandler: week {$weekStart} has no store_id");
        }

        $version = filter_var(data_get($w, 'version'), FILTER_VALIDATE_INT);
        if (! is_int($version) || $version <= 0) {
            throw new \Exception("IncentiveWeekPublishedHandler: {$storeId} {$weekStart} has no valid version");
        }

        $lines = data_get($w, 'lines');
        if (! is_array($lines)) {
            throw new \Exception("IncentiveWeekPublishedHandler: {$storeId} {$weekStart} has no lines");
        }
        foreach ($lines as $line) {
            if (! is_array($line) || ! is_string($line['metric'] ?? null) || $line['metric'] === '') {
                throw new \Exception("IncentiveWeekPublishedHandler: {$storeId} {$weekStart} has a line without a metric");
            }
        }

        $closing = data_get($w, 'closing');
        $closing = is_array($closing) ? $closing : ['online' => 0, 'store' => 0, 'penalty' => 0];

        $score = data_get($w, 'score');

        DB::transaction(function () use ($weekStart, $storeId, $version, $w, $lines, $closing, $score) {
            $row = IncPublishedWeek::query()
                ->where('week_start', $weekStart)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if ($row !== null && $row->version >= $version) {
                if ($row->version > $version) {
                    Log::info('IncentiveWeekPublishedHandler: ignored an older version', [
                        'store_id' => $storeId, 'week_start' => $weekStart,
                        'have' => $row->version, 'got' => $version,
                    ]);
                }

                return;
            }

            $row ??= new IncPublishedWeek(['week_start' => $weekStart, 'store_id' => $storeId]);
            $row->fill([
                'version' => $version,
                'score' => is_numeric($score) ? (float) $score : null,
                'label' => data_get($w, 'label'),
                'lines' => array_values($lines),
                'closing' => $closing,
            ])->save();
        });
    }
}
