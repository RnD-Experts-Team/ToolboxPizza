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
 *
 * `q` (optional, also signed) picks a lower quality ("480p") made by the
 * transcoding server; without it the original plays.
 */
class CourseVideoStreamService
{
    public const ROUTE = 'api.media.course-videos.show';

    public function url(CourseVideo $video, int $userId, ?string $quality = null): string
    {
        return url($this->signedPath($video, $userId, $quality, (int) config('toolbox.courses.stream_url_minutes')));
    }

    /**
     * The transcoding server's link to the ORIGINAL (`u` = 0: no user), on
     * the address that server reaches this app at.
     */
    public function sourceUrl(CourseVideo $video, string $baseUrl, int $hours): string
    {
        return rtrim($baseUrl, '/').$this->signedPath($video, 0, null, $hours * 60);
    }

    /** The file on disk (the original, or one quality of it), or null when it is gone. */
    public function absolutePath(CourseVideo $video, ?string $quality = null): ?string
    {
        $disk = Storage::disk((string) config('toolbox.courses.video_disk'));

        $path = $video->path;
        if ($quality !== null) {
            $path = $video->qualities()->where('quality', $quality)->value('path');
            if ($path === null) {
                return null;
            }
        }

        return $disk->exists($path) ? $disk->path($path) : null;
    }

    private function signedPath(CourseVideo $video, int $userId, ?string $quality, int $minutes): string
    {
        $params = ['videoId' => $video->id, 'u' => $userId];
        if ($quality !== null) {
            $params['q'] = $quality;
        }

        return URL::temporarySignedRoute(self::ROUTE, now()->addMinutes($minutes), $params, absolute: false);
    }
}
