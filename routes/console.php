<?php

use Illuminate\Support\Facades\Schedule;

// Break data is kept config('toolbox.breaks.retention_days') days. 07:00 UTC -
// one hour after the 06:00 cutoff - so a work day is never pruned while it is
// still running. Once a day is pruned it cannot be re-exported.
Schedule::command('breaks:prune')->dailyAt('07:00')->withoutOverlapping()->onOneServer();

// Attachment files. Three ways a file ends up unreferenced - a deleted row past
// retention, an owner force-deleted out from under it, and bytes staged for a
// request that never committed - and this is the only thing that unlinks any of
// them. 07:15 UTC, fifteen minutes after breaks:prune so the two never contend.
Schedule::command('attachments:prune')->dailyAt('07:15')->withoutOverlapping()->onOneServer();

// Course videos have no size limit, so abandoned chunk uploads and videos no
// lesson uses must not pile up. 07:30 UTC, after attachments:prune. Only
// touches things older than toolbox.courses.upload_stale_hours, so an upload
// in progress is never removed.
Schedule::command('courses:prune-uploads')->dailyAt('07:30')->withoutOverlapping()->onOneServer();

// Course reminders to the learner: "due soon" (toolbox.courses.reminder_days_before,
// default 2) and "overdue", each once per enrollment. 08:00 UTC, after the 07:xx
// prunes. Rows are claimed under lock, so an overlapping run sends nothing twice.
Schedule::command('courses:send-reminders')->dailyAt('08:00')->withoutOverlapping()->onOneServer();

// Videos the transcoding server never answered for → failed (the admin can retry).
Schedule::command('courses:transcode-sweep')->hourly()->withoutOverlapping()->onOneServer();

// Safety net for the transactional outbox: PublishOutboxEventJob is the primary
// path, this sweeps up anything the queue lost or never published.
Schedule::command('outbox:publish-pending')->everyFiveMinutes()->withoutOverlapping();

// Calendar reminders: each one reaches its owner's bell within a minute of its
// time. The command claims a reminder before sending it, so it is never sent twice.
// Not in production: the calendar is not launched there yet (the command refuses too).
Schedule::command('calendar:dispatch-reminders')->everyMinute()->withoutOverlapping()->onOneServer()
    ->skip(fn () => app()->isProduction());

/*
 | NOT scheduled, deliberately: breaks:evaluate-milestones.
 |
 | A stateless API has no in-process timer. A user on a break at minute 19
 | crosses their 20-minute milestone with no request in flight and nothing here
 | awake to notice it. So milestones are evaluated on the write paths (start,
 | stop, manual entry, edit, delete) and on every read of the CURRENT work day
 | (GET breaks/active, GET breaks/day) — which is why a firing stores BOTH
 | crossed_at, the true instant computed from the entries, and noticed_at, when
 | evaluation actually ran.
 |
 | With TOOLBOX_NOTIFICATIONS_ENABLED=false that latency is invisible: the
 | firing row is only ever read as part of a summary, which is the same request
 | that created it.
 |
 | TURN THIS ON AT THE SAME TIME AS NOTIFICATIONS. Once a milestone becomes a
 | push, "we noticed when you next asked" is not good enough, and a user who
 | closed the tab is never told at all:
 |
 |     Schedule::command('breaks:evaluate-milestones')
 |         ->everyMinute()
 |         ->withoutOverlapping()
 |         ->onOneServer()
 |         ->skip(fn () => ! config('toolbox.notifications.enabled'));
 */
