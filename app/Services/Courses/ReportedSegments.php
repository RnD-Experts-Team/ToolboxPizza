<?php

namespace App\Services\Courses;

/**
 * Cleans what the player reports - pure arithmetic, no database, no clock.
 *
 * A segment is [start, end] in WHOLE seconds of the video. The player reports
 * fractions; both ends are floored, which never credits a second that was not
 * watched.
 *
 * Nothing is stored from here: LessonProgressService only uses the cleaned
 * segments to move the furthest point reached (lesson_progress.max_position).
 */
final class ReportedSegments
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
     * The furthest second reached, 0 for none.
     *
     * @param  array<int, array{0: int, 1: int}>  $segments
     */
    public static function end(array $segments): int
    {
        return $segments === [] ? 0 : max(array_column($segments, 1));
    }
}
