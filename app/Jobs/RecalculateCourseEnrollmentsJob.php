<?php

namespace App\Jobs;

use App\Models\CourseEnrollment;
use App\Services\Courses\EnrollmentProgressService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recounts every open enrollment of a course after its required lessons
 * changed (a lesson added or removed, or made required / optional).
 *
 * Dispatched after commit by CourseService. Unique per course WHILE WAITING:
 * three quick edits queue one recount, not three. The lock is released the
 * moment the job starts (UntilProcessing, not plain ShouldBeUnique), so an
 * edit made while a recount is already running queues a fresh one instead of
 * being silently dropped.
 *
 * Completed and cancelled rows are not touched - completion never reverts,
 * and a cancelled row is out of every report.
 */
class RecalculateCourseEnrollmentsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Long enough for a course with tens of thousands of enrollments. */
    public int $uniqueFor = 600;

    public function __construct(public readonly int $courseId) {}

    public function uniqueId(): string
    {
        return (string) $this->courseId;
    }

    public function handle(EnrollmentProgressService $progress): void
    {
        CourseEnrollment::query()
            ->where('course_id', $this->courseId)
            ->open()
            ->select('id')
            ->chunkById(500, function (Collection $chunk) use ($progress) {
                foreach ($chunk as $row) {
                    DB::transaction(function () use ($row, $progress) {
                        $enrollment = CourseEnrollment::query()->lockForUpdate()->find($row->id);

                        // Re-checked under the lock: the learner may have
                        // finished it while this job was queued.
                        if ($enrollment && $enrollment->status->isOpen()) {
                            $progress->recalculate($enrollment, activity: false);
                        }
                    });
                }
            });
    }
}
