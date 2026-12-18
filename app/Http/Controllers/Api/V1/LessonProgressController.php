<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LessonProgressRequest;
use App\Services\Courses\LessonProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Watch progress for a video lesson. The player reports on play (empty
 * segments), pause, seek-back, every 30 s of playback, at the end, and on
 * leaving the page (fetch with keepalive - sendBeacon cannot send the token).
 *
 * One report per person and lesson runs at a time and a second never waits:
 * it is answered 429 + Retry-After (the player backs off on that) instead of
 * queueing on the enrollment row lock with an Apache worker held. If the
 * cache is down the lock is skipped (the row lock still serialises).
 */
class LessonProgressController extends Controller
{
    public function __construct(private readonly LessonProgressService $progress) {}

    public function store(LessonProgressRequest $request, int $lessonId): JsonResponse
    {
        $user = $request->user();

        // Lock expiry only matters if the process dies holding it.
        $lock = Cache::lock("course-progress:{$user->id}:{$lessonId}", 15);

        try {
            $acquired = $lock->get();
        } catch (\Throwable $e) {
            // The cache store is down. The lock is only a courtesy that keeps
            // duplicate reports from queueing; the enrollment row lock still
            // serialises them, so go on without it.
            report($e);
            $acquired = null;
        }

        if ($acquired === false) {
            return response()->json(
                ['message' => 'A progress report for this lesson is already being processed.'],
                429,
                ['Retry-After' => '5'],
            );
        }

        try {
            return response()->json(['data' => $this->progress->record(
                $user,
                $lessonId,
                (array) $request->validated('segments'),
                (float) $request->validated('position'),
            )]);
        } finally {
            if ($acquired) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                    // It expires by itself.
                }
            }
        }
    }
}
