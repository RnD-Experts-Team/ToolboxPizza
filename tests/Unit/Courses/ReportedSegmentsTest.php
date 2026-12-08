<?php

namespace Tests\Unit\Courses;

use App\Services\Courses\ReportedSegments;
use PHPUnit\Framework\TestCase;

class ReportedSegmentsTest extends TestCase
{
    public function test_fractions_are_floored_so_no_unwatched_second_is_credited(): void
    {
        $this->assertSame([[0, 30], [30, 60]], ReportedSegments::clamp([[0, 30.4], [30.4, 60.8]], 0, 600));
    }

    public function test_ranges_are_clamped_to_the_video(): void
    {
        $this->assertSame([[0, 10], [590, 600]], ReportedSegments::clamp([[-5, 10], [590, 700]], 0, 600));
    }

    public function test_empty_reversed_and_malformed_ranges_are_dropped(): void
    {
        $this->assertSame([], ReportedSegments::clamp([
            [10, 10], [20, 5], [1], [1, 2, 3], ['a', 5], 'x', [INF, 5], [0.2, 0.9],
        ], 0, 600));
    }

    public function test_end_is_the_furthest_second(): void
    {
        $this->assertSame(60, ReportedSegments::end([[0, 30], [40, 60], [10, 20]]));
        $this->assertSame(0, ReportedSegments::end([]));
    }
}
