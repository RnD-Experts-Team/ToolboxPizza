<?php

namespace App\Console\Commands;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Services\Courses\CourseAnnouncementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives the named courses their announcement: for each one that is not
 * archived and has people enrolled, one announcement.upsert per 500 of them
 * with notify=false, so the announcement is there without a bell notification
 * for each. Safe to run again - NotificationsPizza upserts by (source,
 * source_ref) and only adds the recipients it is missing.
 */
class AnnounceCoursesCommand extends Command
{
    protected $signature = 'courses:announce {course* : Id of a course to announce to the people already enrolled}';

    protected $description = 'Publish announcements (without notifying) for the people enrolled in the given courses';

    public function handle(CourseAnnouncementService $announcements): int
    {
        if (! $announcements->enabled()) {
            $this->warn('Course notifications are off (TOOLBOX_COURSE_NOTIFICATIONS_ENABLED): nothing published.');

            return self::SUCCESS;
        }

        $courses = $users = $events = 0;

        Course::query()
            ->whereIn('id', array_map('intval', (array) $this->argument('course')))
            ->where('status', '!=', CourseStatus::Archived->value)
            ->whereHas('enrollments', fn ($q) => $q->where('status', '!=', CourseEnrollmentStatus::Cancelled->value))
            ->orderBy('id')
            ->each(function (Course $course) use ($announcements, &$courses, &$users, &$events) {
                $sent = DB::transaction(fn () => $announcements->announceExisting($course));

                $courses++;
                $users += $sent['users'];
                $events += $sent['events'];
            });

        $this->info("Announced {$courses} course(s) to {$users} enrolled user(s) in {$events} event(s), without notifying.");

        return self::SUCCESS;
    }
}
