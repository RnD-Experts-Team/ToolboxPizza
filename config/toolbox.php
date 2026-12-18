<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Work day
    |--------------------------------------------------------------------------
    | A work day runs from cutoff_hour to cutoff_hour, and a break belongs to
    | the day it STARTED in — a break that starts 23:00 and ends 07:00 the next
    | morning counts ENTIRELY against the day it started, not split across two.
    |
    | UTC deliberately: the boundary never shifts under DST, which a local-time
    | cutoff would. This WILL change one day, so nothing may hardcode 6 —
    | WorkDayResolver is constructed with these values and is the only place
    | the arithmetic lives.
    |
    | Changing it is NOT retroactive: break_entries.work_date is stored, so
    | existing rows keep the boundary they were written under and a summary
    | spanning the change is internally inconsistent. With 30-day retention it
    | self-heals in a month; change it on a quiet day.
    */
    'work_day' => [
        'cutoff_hour' => (int) env('TOOLBOX_WORK_DAY_CUTOFF_HOUR', 6),
        'timezone' => env('TOOLBOX_WORK_DAY_TIMEZONE', 'UTC'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Breaks
    |--------------------------------------------------------------------------
    | The allowance is per-user and the user sets their own; this is only the
    | value a brand-new user_break_settings row is created with.
    |
    | retention_days is the whole story for break data: breaks:prune deletes
    | entries, their notes and their milestone firings past this horizon. Once
    | a day is pruned it cannot be re-exported.
    */
    'breaks' => [
        'default_daily_allowance_minutes' => (int) env('TOOLBOX_DEFAULT_ALLOWANCE_MINUTES', 50),
        'retention_days' => (int) env('TOOLBOX_BREAK_RETENTION_DAYS', 30),
        'max_milestones' => (int) env('TOOLBOX_MAX_MILESTONES', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    | OFF by default, and shipped that way deliberately. A milestone crossing
    | is recorded in break_milestone_firings either way; this only decides
    | whether an outbox row is written for it.
    |
    | When enabled, BreakMilestoneService writes a notifications.v1.notification.send
    | envelope onto the outbox inside the same transaction as the firing row;
    | NotificationsPizza consumes it and broadcasts over ITS Reverb. Nothing
    | about Reverb, Echo or Pusher belongs in this service.
    |
    | TURNING THIS ON MUST BE PAIRED with scheduling breaks:evaluate-milestones
    | — see the commented block in routes/console.php for why.
    |
    | action_url is where the dashboard shows a day; built from config, never
    | hardcoded, because ToolboxPizza does not own the dashboard's routing.
    */
    'notifications' => [
        'enabled' => (bool) env('TOOLBOX_NOTIFICATIONS_ENABLED', false),
        'action_url' => env('TOOLBOX_BREAKS_ACTION_URL', '/toolbox/breaks'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Realtime
    |--------------------------------------------------------------------------
    | Live break state pushed to the user's socket over NotificationsPizza's
    | Reverb, on the same private-users.{id} channel the dashboard already
    | holds. No Reverb process here, and no second Echo connection there.
    |
    | Separate from notifications.enabled deliberately: live sync and milestone
    | toasts are different products, wanted independently, and they fail
    | independently.
    |
    | OFF by default because of DEPLOY ORDERING, not caution. The transport is
    | notifications.v1.broadcast.send, which NotificationsPizza only handles
    | once its BroadcastSendHandler is deployed. Turning this on first means
    | that service's consumer throws "No handler for subject" and parks the
    | messages. Deploy NotificationsPizza, then flip this.
    */
    'realtime' => [
        'enabled' => (bool) env('TOOLBOX_REALTIME_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tickets
    |--------------------------------------------------------------------------
    | Notifications default ON: a ticket nobody is told about is not a ticket,
    | unlike a break milestone toast. Realtime defaults OFF for the same
    | deploy-ordering reason as breaks - NotificationsPizza must be carrying
    | BroadcastSendHandler first or its consumer parks the messages.
    |
    | Own flags rather than the break ones, so tickets can ship without also
    | flipping break toasts.
    */
    'tickets' => [
        'action_url' => env('TOOLBOX_TICKETS_ACTION_URL', '/toolbox/tickets'),

        'notifications' => [
            'enabled' => (bool) env('TOOLBOX_TICKET_NOTIFICATIONS_ENABLED', true),
        ],

        'realtime' => [
            'enabled' => (bool) env('TOOLBOX_TICKET_REALTIME_ENABLED', false),
        ],

        'attachments' => [
            // Public, matching MaintenancePizza: files are served straight off
            // the storage:link symlink and the URL is embedded in the JSON.
            // That means the BYTES ARE UNAUTHENTICATED - anyone holding the
            // link reads the file. Recorded per row, so switching this later
            // does not strand existing files.
            //
            // `php artisan storage:link` is a required deploy step.
            'disk' => env('TOOLBOX_ATTACHMENT_DISK', 'public'),

            'max_kilobytes' => (int) env('TOOLBOX_ATTACHMENT_MAX_KB', 10240),
            'max_per_request' => (int) env('TOOLBOX_ATTACHMENT_MAX_COUNT', 10),

            // Checked against the SNIFFED type, not the filename. text/html and
            // image/svg+xml are absent on purpose: both execute script, and on
            // a publicly-served disk that is stored XSS on our own origin.
            'allowed_mimetypes' => [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic',
                'application/pdf', 'text/plain', 'text/csv',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'video/mp4', 'video/quicktime',
            ],

            // How long a soft-deleted attachment's bytes survive, and how long a
            // freshly-staged file is protected from the orphan sweep.
            'retention_days' => (int) env('TOOLBOX_ATTACHMENT_RETENTION_DAYS', 30),
            'grace_hours' => (int) env('TOOLBOX_ATTACHMENT_GRACE_HOURS', 24),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Courses
    |--------------------------------------------------------------------------
    |
    | Video + quiz training assigned by HQ. See docs/COURSES_IMPLEMENTATION_TASKS.md.
    |
    | The completion threshold is FIXED system-wide by decision - deliberately
    | not an env var, so it cannot drift per server. Seeking is always blocked
    | and playback is 1x only; the two tolerances below are how much slack the
    | server gives a real player (buffering, clock skew), not a feature switch.
    */
    'courses' => [
        // A video lesson completes once this share of it was watched.
        'completion_threshold' => 90,

        // A watched segment may start at most this far past the furthest point
        // already reached; anything later is a seek and is ignored.
        'seek_tolerance_seconds' => (int) env('TOOLBOX_COURSES_SEEK_TOLERANCE', 5),

        // Watched time accepted per report is capped at the real time since the
        // last report plus this - nobody watches faster than 1x.
        'wallclock_tolerance_seconds' => (int) env('TOOLBOX_COURSES_WALLCLOCK_TOLERANCE', 5),

        // The very first report of a lesson has no earlier report to measure
        // real time from. The player should send an empty "start" report when
        // playback begins; if it did not, at most this much of the first
        // report is credited (once per lesson - the most a cheat could gain).
        'first_report_grace_seconds' => (int) env('TOOLBOX_COURSES_FIRST_REPORT_GRACE', 60),

        // PRIVATE disk: videos are served only through a signed URL. Covers go
        // on `public` - they are not sensitive and <img> sends no bearer.
        'video_disk' => env('TOOLBOX_COURSES_VIDEO_DISK', 'local'),
        'cover_disk' => env('TOOLBOX_COURSES_COVER_DISK', 'public'),

        // The chunk size we WANT. The server lowers it at runtime to fit the
        // live PHP upload_max_filesize / post_max_size, so no php.ini change is
        // needed. Set it to 1 where nginx keeps its 1 MB client_max_body_size.
        'chunk_size_mb' => (int) env('TOOLBOX_COURSES_CHUNK_SIZE_MB', 5),

        // Let nginx send the video bytes (X-Accel-Redirect) instead of PHP: set
        // this to the internal location below, e.g. /_course_videos. Empty =
        // PHP streams the file itself (dev, tests, safe fallback).
        //
        // # Toolbox storage mounted read-only into nginx, e.g. /srv/toolbox-storage = <toolbox>/storage/app/private
        // location /_course_videos/ {
        //     internal;
        //     alias /srv/toolbox-storage/;
        //     sendfile on;
        //     tcp_nopush on;
        //     aio threads;
        //     # Fair share of the upload: a fast viewer gets its first 2 MB at
        //     # full speed, then 4 Mbit/s - above 720p's 2.6 - so one fast
        //     # connection buffering ahead cannot starve everyone else.
        //     limit_rate_after 2m;
        //     limit_rate 512k;
        //     open_file_cache max=1000 inactive=60s;
        //     add_header Cache-Control "private, max-age=3600" always;
        // }
        'video_accel_prefix' => env('TOOLBOX_COURSES_VIDEO_ACCEL_PREFIX', ''),

        // How long a signed stream URL stays valid.
        'stream_url_minutes' => (int) env('TOOLBOX_COURSES_STREAM_URL_MINUTES', 240),

        // Chunk folders no lesson was created from are pruned after this.
        'upload_stale_hours' => (int) env('TOOLBOX_COURSES_UPLOAD_STALE_HOURS', 24),

        // Defaults for a new quiz lesson.
        'quiz_pass_percent' => 80,
        'quiz_max_attempts' => 3,

        // The same answers arriving again within this many seconds of the last
        // attempt are a double click or a retry: that attempt is returned and
        // nothing is counted. (The client never sends an attempt number.)
        'quiz_resend_window_seconds' => 10,

        // The "due soon" reminder goes out this many days before the due date.
        'reminder_days_before' => (int) env('TOOLBOX_COURSES_REMINDER_DAYS_BEFORE', 2),

        // Where an announcement or a reminder sends the learner in b-dashboard-pizza:
        // this path + '/' + the course id.
        'action_url' => env('TOOLBOX_COURSES_ACTION_URL', '/dashboard/courses'),

        'notifications' => [
            'enabled' => (bool) env('TOOLBOX_COURSE_NOTIFICATIONS_ENABLED', true),
        ],

        /*
         | Lower qualities (360p / 480p / 720p) from the transcoding server
         | (videotranscoding.rdexperts.tech). On when the url and the api key
         | are both set; off, a new video simply plays its original.
         |
         | The server must reach this app from outside (it downloads the
         | original and POSTs its callback to APP_URL), so it cannot work
         | against a localhost Toolbox. Its two jobs run on the `long` queue
         | connection (config/queue.php), which needs its own worker.
         */
        'transcoding' => [
            'url' => (string) env('TOOLBOX_TRANSCODING_URL', ''),
            'api_key' => (string) env('TOOLBOX_TRANSCODING_API_KEY', ''),
            // OUR key on that server. The server keeps jobs per (project_key, video_id).
            'project_key' => (string) (env('TOOLBOX_TRANSCODING_PROJECT_KEY') ?: 'toolbox_courses'),
        ],
    ],
];
