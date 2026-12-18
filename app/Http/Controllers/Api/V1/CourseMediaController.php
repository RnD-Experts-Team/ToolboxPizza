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
        $path = $video ? $this->streams->absolutePath($video, $quality) : null;

        if ($path === null) {
            abort(404);
        }

        return $this->streamWithRangeSupport($request, $path, $quality === null ? $video->mime_type : 'video/mp4', (int) filesize($path), [
            // The link itself expires; the browser may keep what it fetched
            // for the session, but no shared cache may.
            'Cache-Control' => 'private, max-age=3600',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
