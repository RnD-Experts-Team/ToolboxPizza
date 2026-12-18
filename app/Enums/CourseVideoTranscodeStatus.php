<?php

namespace App\Enums;

/**
 * Where a video's lower qualities stand. The original plays in every state.
 *
 *  none        transcoding was off when the video arrived (or never asked)
 *  pending     waiting to be sent to the transcoding server
 *  processing  the server took it; waiting for its callback
 *  completed   at least one quality is stored
 *  failed      the server refused or failed, nothing could be downloaded,
 *              or no callback came in time (courses:transcode-sweep)
 */
enum CourseVideoTranscodeStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';

    public function isRunning(): bool
    {
        return $this === self::Pending || $this === self::Processing;
    }
}
