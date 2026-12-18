<?php

namespace App\Enums;

/**
 * Where a video's lower qualities stand. The original plays in every state.
 *
 *  none        nothing to make: transcoding is not set up, or the video is
 *              no taller than the lowest quality
 *  pending     waiting to be sent to the transcoding server
 *  processing  the server took it; waiting for its callback
 *  downloading the callback came; the qualities are being fetched
 *  completed   at least one quality is stored
 *  failed      the server refused or failed, nothing could be downloaded,
 *              or no answer came in time (courses:transcode-sweep)
 */
enum CourseVideoTranscodeStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Processing = 'processing';
    case Downloading = 'downloading';
    case Completed = 'completed';
    case Failed = 'failed';

    public function isRunning(): bool
    {
        return $this === self::Pending || $this === self::Processing || $this === self::Downloading;
    }
}
