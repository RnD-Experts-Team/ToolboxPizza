<?php

namespace App\Services\Courses;

/**
 * Pure arithmetic over watched ranges - no database, no clock.
 *
 * A segment is [start, end] in WHOLE seconds of the video. The player reports
 * fractions; both ends are floored, which never credits a second that was not
 * watched, and keeps back-to-back reports touching ([0,30.4] + [30.4,60.8] →
 * [0,30] + [30,60] → [0,60]).
 */
final class SegmentMerger
{
    /**
     * Floors, clamps to [min, max], drops anything empty or malformed.
     *
     * @param  array<int, mixed>  $segments
     * @return array<int, array{0: int, 1: int}>
     */
    public static function clamp(array $segments, int $min, int $max): array
    {
        $clean = [];

        foreach ($segments as $segment) {
            if (! is_array($segment) || count($segment) !== 2) {
                continue;
            }

            [$start, $end] = array_values($segment);
            if (! is_numeric($start) || ! is_numeric($end) || ! is_finite((float) $start) || ! is_finite((float) $end)) {
                continue;
            }

            $start = max($min, min($max, (int) floor((float) $start)));
            $end = max($min, min($max, (int) floor((float) $end)));

            if ($end > $start) {
                $clean[] = [$start, $end];
            }
        }

        return $clean;
    }

    /**
     * Sorted, with overlapping or touching ranges joined. The result never
     * grows without bound: with seeking blocked it is one or two pairs.
     *
     * @param  array<int, array{0: int, 1: int}>  $segments
     * @return array<int, array{0: int, 1: int}>
     */
    public static function merge(array $segments): array
    {
        usort($segments, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $merged = [];
        foreach ($segments as [$start, $end]) {
            if ($end <= $start) {
                continue;
            }

            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * Seconds covered. Pass merged segments, or overlaps count twice.
     *
     * @param  array<int, array{0: int, 1: int}>  $segments
     */
    public static function total(array $segments): int
    {
        return array_sum(array_map(fn (array $s) => $s[1] - $s[0], $segments));
    }

    /**
     * The furthest second reached, 0 for none.
     *
     * @param  array<int, array{0: int, 1: int}>  $segments
     */
    public static function end(array $segments): int
    {
        return $segments === [] ? 0 : max(array_column($segments, 1));
    }
}
