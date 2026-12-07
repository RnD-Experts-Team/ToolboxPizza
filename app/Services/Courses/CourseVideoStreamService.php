<?php

namespace App\Services\Courses;

use App\Models\CourseVideo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Signed playback URLs for course videos.
 *
 * A <video> tag cannot send the bearer token, so the stream route sits outside
 * auth.token.store and is protected by a time-limited signature instead.
 *
 * Signed RELATIVE (path + query only, checked with `signed:relative`): behind
 * a proxy or gateway the host and scheme Toolbox sees can differ from the ones
 * the browser used, and an absolute signature would then never match. The URL
 * handed out is still absolute, built like every other URL this app returns.
 *
 * `u` is the user the link was made for. It is inside the signature, so it
 * cannot be changed, and it puts the viewer in the access logs.
 */
class CourseVideoStreamService
{
    public const ROUTE = 'api.media.course-videos.show';

    public function url(CourseVideo $video, int $userId): string
    {
        $relative = URL::temporarySignedRoute(
            self::ROUTE,
            now()->addMinutes((int) config('toolbox.courses.stream_url_minutes')),
            ['videoId' => $video->id, 'u' => $userId],
            absolute: false,
        );

        return url($relative);
    }

    /** The file on disk, or null when it is gone. */
    public function absolutePath(CourseVideo $video): ?string
    {
        $disk = Storage::disk((string) config('toolbox.courses.video_disk'));

        return $disk->exists($video->path) ? $disk->path($video->path) : null;
    }
}
