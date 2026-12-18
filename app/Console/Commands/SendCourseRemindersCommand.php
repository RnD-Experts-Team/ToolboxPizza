<?php

namespace App\Console\Commands;

use App\Services\Courses\CourseReminderService;
use Illuminate\Console\Command;

/**
 * Sends the course "due soon" and "overdue" reminders, each once per
 * enrollment, to the learner. Scheduled daily at 08:00 UTC
 * (routes/console.php). See CourseReminderService for the rules.
 *
 * With course notifications switched off (TOOLBOX_COURSE_NOTIFICATIONS_ENABLED
 * =false) nothing is sent AND nothing is marked, so no reminder is used up.
 */
class SendCourseRemindersCommand extends Command
{
    protected $signature = 'courses:send-reminders
                            {--dry-run : Count what would be sent, send and mark nothing.}';

    protected $description = 'Send course due-soon and overdue reminders to learners';

    public function handle(CourseReminderService $reminders): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! config('toolbox.courses.notifications.enabled')) {
            $this->warn('Course notifications are off (TOOLBOX_COURSE_NOTIFICATIONS_ENABLED) - nothing sent.');

            return self::SUCCESS;
        }

        $counts = $reminders->run($dryRun);

        $this->info(($dryRun ? 'Would send' : 'Sent').':');
        $this->info('  due soon: '.$counts[CourseReminderService::DUE_SOON]);
        $this->info('  overdue:  '.$counts[CourseReminderService::OVERDUE]);

        if ($dryRun) {
            $this->warn('Dry run - nothing was sent or marked.');
        }

        return self::SUCCESS;
    }
}
