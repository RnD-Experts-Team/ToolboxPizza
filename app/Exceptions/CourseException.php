<?php

namespace App\Exceptions;

use App\Enums\CourseStatus;

/**
 * Every failure the courses module can return. The `code` is the contract the
 * frontend branches on; context keys are documented per constructor.
 *
 * Something the caller may not see (a course not assigned to them) is never
 * one of these: it is a plain 404.
 */
class CourseException extends ToolboxException
{
    // ── Course ─────────────────────────────────────────────────────────────

    /** Assigning a draft or archived course. */
    public static function notPublished(CourseStatus $status): self
    {
        return new self(
            "A {$status->label()} course cannot be assigned. Publish it first.",
            'COURSE_NOT_PUBLISHED',
            409,
            ['status' => $status->value],
        );
    }

    /**
     * Publishing a course that is not ready. Each problem is a short machine
     * key plus the lesson it is about, so the UI can point at it.
     *
     * @param  array<int, array{problem: string, lesson_id?: int}>  $problems
     */
    public static function notReady(array $problems): self
    {
        return new self('This course is not ready to publish.', 'COURSE_NOT_READY', 422, ['problems' => $problems]);
    }

    public static function archived(): self
    {
        return new self('An archived course cannot be changed. Restore it first.', 'COURSE_ARCHIVED', 409);
    }

    /** Hands back the moves that ARE allowed, so the UI can render them. */
    public static function statusTransition(CourseStatus $from, CourseStatus $to): self
    {
        return new self(
            "A {$from->label()} course cannot move to {$to->label()}.",
            'COURSE_STATUS_TRANSITION',
            409,
            [
                'from' => $from->value,
                'to' => $to->value,
                'allowed' => array_map(fn (CourseStatus $s) => $s->value, $from->allowedTransitions()),
            ],
        );
    }

    /**
     * `lesson_order` must list every live lesson of the course exactly once.
     *
     * @param  array<int, int>  $missing  lessons of the course left out
     * @param  array<int, int>  $unknown  ids that are not lessons of the course (or repeated)
     */
    public static function lessonOrderMismatch(array $missing, array $unknown): self
    {
        return new self(
            'The new order must list every lesson of the course exactly once.',
            'LESSON_ORDER_MISMATCH',
            422,
            ['missing' => array_values($missing), 'unknown' => array_values($unknown)],
        );
    }

    // ── Lesson ─────────────────────────────────────────────────────────────

    /** Progress or an attempt on a lesson that is not open yet. */
    public static function lessonLocked(int $blockingLessonId): self
    {
        return new self(
            'Finish the required lesson before this one first.',
            'LESSON_LOCKED',
            409,
            ['blocking_lesson_id' => $blockingLessonId],
        );
    }

    /** Replacing a video someone already started. Add a new lesson instead. */
    public static function lessonHasProgress(): self
    {
        return new self(
            'People have already started this video, so it cannot be replaced. Add a new lesson instead.',
            'LESSON_HAS_PROGRESS',
            409,
        );
    }

    // ── Quiz ───────────────────────────────────────────────────────────────

    /** Replacing questions after the first attempt. Add a new quiz instead. */
    public static function quizLocked(): self
    {
        return new self(
            'Someone has already taken this quiz, so its questions cannot change. Add a new quiz instead.',
            'QUIZ_LOCKED',
            409,
        );
    }

    /**
     * A question or option list with the wrong shape.
     *
     * @param  string  $reason  e.g. too_few_options, single_needs_one_correct, multiple_needs_a_correct
     */
    public static function quizInvalid(string $reason, ?int $questionIndex = null): self
    {
        return new self(
            'One of the quiz questions is not valid.',
            'QUIZ_INVALID',
            422,
            array_filter(['reason' => $reason, 'question_index' => $questionIndex], fn ($v) => $v !== null),
        );
    }

    public static function quizNoAttemptsLeft(int $allowed): self
    {
        return new self('There are no attempts left for this quiz.', 'QUIZ_NO_ATTEMPTS_LEFT', 409, ['allowed' => $allowed]);
    }

    public static function quizAlreadyPassed(): self
    {
        return new self('You have already passed this quiz.', 'QUIZ_ALREADY_PASSED', 409);
    }

    // ── Video upload ───────────────────────────────────────────────────────

    /**
     * @param  array<int, int>  $missing  chunk indexes not received yet
     */
    public static function videoUploadIncomplete(array $missing): self
    {
        return new self(
            'Some parts of the video have not been uploaded yet.',
            'VIDEO_UPLOAD_INCOMPLETE',
            422,
            ['missing' => array_values($missing)],
        );
    }

    /**
     * No such upload for this user: never started, cancelled, already used by
     * a lesson, pruned - or someone else's (uploads belong to their starter).
     */
    public static function videoUploadNotFound(): self
    {
        return new self('This upload does not exist or has expired. Start the upload again.', 'VIDEO_UPLOAD_NOT_FOUND', 404);
    }

    /** The same upload is being turned into a lesson by another request right now (a double click). */
    public static function videoUploadBusy(): self
    {
        return new self(
            'This video is already being added. Wait for that to finish.',
            'VIDEO_UPLOAD_BUSY',
            409,
        );
    }

    /**
     * @param  string  $reason  not_mp4 | size_mismatch
     */
    public static function videoUploadInvalid(string $reason): self
    {
        return new self('The uploaded video is not valid.', 'VIDEO_UPLOAD_INVALID', 422, ['reason' => $reason]);
    }

    // ── Video qualities (transcoding) ──────────────────────────────────────

    public static function transcodingDisabled(): self
    {
        return new self('Video qualities are not set up on this server.', 'TRANSCODING_DISABLED', 409);
    }

    public static function transcodeNoVideo(): self
    {
        return new self('This lesson has no video.', 'TRANSCODE_NO_VIDEO', 422);
    }

    /** Asked while a request is still waiting for the server (status: pending | processing). */
    public static function transcodeRunning(string $status): self
    {
        return new self('The qualities of this video are still being made.', 'TRANSCODE_RUNNING', 409, ['status' => $status]);
    }

    // ── Enrollment ─────────────────────────────────────────────────────────

    public static function enrollmentNotActive(): self
    {
        return new self('This assignment was cancelled. Assign the course again instead.', 'ENROLLMENT_NOT_ACTIVE', 409);
    }
}
