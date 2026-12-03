<?php

namespace Tests\Unit\Courses;

use App\Services\Courses\SegmentMerger;
use PHPUnit\Framework\TestCase;

class SegmentMergerTest extends TestCase
{
    public function test_overlapping_and_touching_ranges_merge(): void
    {
        $this->assertSame([[0, 300]], SegmentMerger::merge([[100, 300], [0, 120]]));
        $this->assertSame([[0, 60]], SegmentMerger::merge([[0, 30], [30, 60]]));
        $this->assertSame([[0, 30], [40, 60]], SegmentMerger::merge([[40, 60], [0, 30]]));
        $this->assertSame([[0, 50]], SegmentMerger::merge([[0, 50], [10, 20]]), 'contained');
    }

    public function test_fractions_are_floored_so_back_to_back_reports_still_touch(): void
    {
        $clean = SegmentMerger::clamp([[0, 30.4], [30.4, 60.8]], 0, 600);

        $this->assertSame([[0, 30], [30, 60]], $clean);
        $this->assertSame([[0, 60]], SegmentMerger::merge($clean));
    }

    public function test_ranges_are_clamped_to_the_video(): void
    {
        $this->assertSame([[0, 10], [590, 600]], SegmentMerger::clamp([[-5, 10], [590, 700]], 0, 600));
    }

    public function test_empty_reversed_and_malformed_ranges_are_dropped(): void
    {
        $this->assertSame([], SegmentMerger::clamp([
            [10, 10], [20, 5], [1], [1, 2, 3], ['a', 5], 'x', [INF, 5], [0.2, 0.9],
        ], 0, 600));
    }

    public function test_total_and_end(): void
    {
        $merged = [[0, 30], [40, 60]];

        $this->assertSame(50, SegmentMerger::total($merged));
        $this->assertSame(60, SegmentMerger::end($merged));
        $this->assertSame(0, SegmentMerger::total([]));
        $this->assertSame(0, SegmentMerger::end([]));
    }
}
