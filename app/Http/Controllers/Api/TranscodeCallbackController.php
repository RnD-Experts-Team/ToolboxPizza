<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The transcoding server's callback. No bearer token - the server has none.
 * The secret in the URL (made for this one request) and our project key in
 * the body prove it (CourseVideoTranscodeService::callback).
 */
class TranscodeCallbackController extends Controller
{
    public function __invoke(Request $request, string $secret, CourseVideoTranscodeService $transcoding): JsonResponse
    {
        $transcoding->callback($secret, $request->all());

        return response()->json(['message' => 'Callback received.']);
    }
}
