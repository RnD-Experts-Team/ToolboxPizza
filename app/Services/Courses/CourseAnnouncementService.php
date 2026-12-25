<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseType;
use App\Services\ToolboxEvents\ToolboxOutboxService;
use Illuminate\Support\Str;

/**
 * A course, as an announcement for the people it is assigned to.
 *
 * NotificationsPizza keeps one announcement per (source, source_ref) - here
 * `toolbox.course` and the course id - and shows it only to its recipients,
 * with a button that opens the course. Two subjects, both written to the
 * outbox inside the caller's transaction:
 *
 *   announcement.upsert             the announcement itself, and the people to
 *                                   add to it (`users`; [] = just refresh it)
 *   announcement.recipients.remove  people who no longer have the course
 *
 * Every payload carries `version`: milliseconds since the epoch when the event
 * was recorded, so NotificationsPizza can drop a stale event that arrives after
 * a newer one. An upsert also carries `notify`: true rings the bell for the
 * `users` it adds, false adds them silently (courses:announce backfills the
 * assignments that existed before announcements did).
 *
 * `audience` is "everyone" while the course is in the library (public and
 * published) - NotificationsPizza then shows it to all and rings everyone once
 * when it turns so - and "users" otherwise (just the people given it). It is
 * "users" for a public draft, so publishing it is what rings everyone.
 *
 * `type` is the course's type ("Courses" when it has none), so the dashboard
 * can group them. A course is never deleted, only archived - that is
 * `is_active` false, which hides the announcement from everyone.
 *
 * Off with the same switch as the other course notifications.
 */
class CourseAnnouncementService
{
    public const SOURCE = 'toolbox.course';

    private const DEFAULT_TYPE = 'Courses';

    /** Recipients per envelope. */
    private const BATCH = 500;

    public function __construct(private readonly ToolboxOutboxService $outbox) {}

    /**
     * Announce the course to people newly given it, 500 per event. With no
     * one it only refreshes what the announcement says.
     *
     * @param  array<int, int>  $userIds
     */
    public function upsert(Course $course, array $userIds = [], bool $notify = true): void
    {
        if (! $this->enabled()) {
            return;
        }

        $version = $this->version();

        $type = $this->typeName($course);

        $announcement = [
            'source' => self::SOURCE,
            'source_ref' => (string) $course->id,
            'type' => $type,
            'title' => $course->title,
            'body' => $this->body($course),
            'action_label' => $this->actionLabel($type),
            'action_url' => rtrim((string) config('toolbox.courses.action_url'), '/').'/'.$course->id,
            'is_active' => $course->status === CourseStatus::Published,
            'audience' => $this->isForEveryone($course) ? 'everyone' : 'users',
            'notify' => $notify,
            'version' => $version,
        ];

        foreach (array_chunk(array_values($userIds), self::BATCH) ?: [[]] as $chunk) {
            $this->outbox->publish('notifications.v1.announcement.upsert', $announcement + ['users' => $chunk]);
        }
    }

    /**
     * These people no longer have the course: their announcement goes.
     *
     * @param  array<int, int>  $userIds
     */
    public function removeRecipients(Course $course, array $userIds): void
    {
        if (! $this->enabled()) {
            return;
        }

        $version = $this->version();

        foreach (array_chunk(array_values($userIds), self::BATCH) as $chunk) {
            $this->outbox->publish('notifications.v1.announcement.recipients.remove', [
                'source' => self::SOURCE,
                'source_ref' => (string) $course->id,
                'users' => $chunk,
                'version' => $version,
            ]);
        }
    }

    /**
     * Title, type, description, published/archived or public changed: bring
     * the announcement up to date - if anyone was ever given the course, or it
     * is (or just stopped being) public. Becoming public rings everyone;
     * stopping does not ring anyone.
     */
    public function refresh(Course $course): void
    {
        if (! $this->enabled()) {
            return;
        }

        if ($course->is_public || $course->wasChanged('is_public') || $course->enrollments()->exists()) {
            $this->upsert($course, notify: $this->isForEveryone($course));
        }
    }

    /** In the course library: public and published. */
    private function isForEveryone(Course $course): bool
    {
        return $course->is_public && $course->status === CourseStatus::Published;
    }

    /** A type was renamed: every announced course of it carries the new name. */
    public function refreshType(CourseType $type): void
    {
        if (! $this->enabled()) {
            return;
        }

        Course::query()->where('course_type_id', $type->id)
            ->where(fn ($q) => $q->where('is_public', true)->orWhereHas('enrollments'))
            ->each(fn (Course $c) => $this->upsert($c));
    }

    /**
     * courses:announce - everyone with an open or finished enrollment gets the
     * announcement, silently (no bell). Safe to repeat: NotificationsPizza
     * upserts by (source, source_ref) and only adds the missing recipients.
     *
     * @return array{users: int, events: int}
     */
    public function announceExisting(Course $course): array
    {
        $users = 0;
        $events = 0;

        $course->enrollments()
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->chunk(self::BATCH)
            ->each(function ($chunk) use ($course, &$users, &$events) {
                $this->upsert($course, $chunk->map(fn ($id) => (int) $id)->all(), notify: false);
                $users += $chunk->count();
                $events++;
            });

        return ['users' => $users, 'events' => $events];
    }

    public function enabled(): bool
    {
        return (bool) config('toolbox.courses.notifications.enabled');
    }

    /** Milliseconds since the epoch, taken when the event is recorded. */
    private function version(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function typeName(Course $course): string
    {
        $name = $course->course_type_id ? CourseType::withTrashed()->whereKey($course->course_type_id)->value('name') : null;

        return $name ?: self::DEFAULT_TYPE;
    }

    /** The button names what it opens: "Open Meeting" for a Meeting, "Open course" with no type. */
    private function actionLabel(string $type): string
    {
        return $type === self::DEFAULT_TYPE ? 'Open course' : 'Open '.$type;
    }

    /** The start of the description, markup dropped. One announcement serves every assignee, so no due date. */
    private function body(Course $course): string
    {
        $about = Str::limit(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $course->description))), 200);

        return $about !== '' ? $about : 'Open the course to get started.';
    }
}
