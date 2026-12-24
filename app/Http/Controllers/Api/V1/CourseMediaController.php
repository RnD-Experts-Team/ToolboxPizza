<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\StreamsRangedFiles;
use App\Http\Controllers\Controller;
use App\Models\CourseVideo;
use App\Services\Courses\CourseVideoStreamService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Plays a course video. No bearer token: the `signed:relative` middleware
 * already proved the link was made by Toolbox, for this video, and has not
 * expired (CourseVideoStreamService).
 *
 * With toolbox.courses.video_accel_prefix set, PHP only answers "yes, this
 * one" and nginx serves the bytes (X-Accel-Redirect), Range included, so a
 * slow viewer holds no Apache worker. Without it PHP streams the file itself.
 */
class CourseMediaController extends Controller
{
    use StreamsRangedFiles;

    public function __construct(private readonly CourseVideoStreamService $streams) {}

    public function show(Request $request, int $videoId): StreamedResponse|Response
    {
        $video = CourseVideo::query()->find($videoId);
        // `q` is inside the signature: a lower quality, or the original without it.
        $quality = $request->query('q');
        $quality = is_string($quality) && $quality !== '' ? $quality : null;
        $relative = $video ? $this->streams->diskPath($video, $quality) : null;

        if ($relative === null) {
            abort(404);
        }

        $mime = $quality === null ? $video->mime_type : 'video/mp4';
        $headers = [
            // The link itself expires; the browser may keep what it fetched
            // for the session, but no shared cache may.
            'Cache-Control' => 'private, max-age=3600',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $prefix = rtrim((string) config('toolbox.courses.video_accel_prefix'), '/');
        if ($prefix !== '') {
            $encoded = implode('/', array_map('rawurlencode', explode('/', ltrim($relative, '/'))));

            return response('', 200, $headers + [
                'Content-Type' => $mime,
                'X-Accel-Redirect' => "{$prefix}/{$encoded}",
                'X-Accel-Buffering' => 'no',
                // nginx caps each viewer's speed. The transcoding server (u = 0) takes the
                // whole original once, so the cap only eats into its time.
            ] + ($request->query('u') === '0' ? ['X-Accel-Limit-Rate' => 'off'] : []));
        }

        $path = $this->streams->absolutePath($video, $quality);
        if ($path === null) {
            abort(404);
        }

        return $this->streamWithRangeSupport($request, $path, $mime, (int) filesize($path), $headers);
    }
}
