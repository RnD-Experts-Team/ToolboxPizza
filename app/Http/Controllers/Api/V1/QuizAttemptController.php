<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\QuizAttemptRequest;
use App\Services\Courses\QuizService;
use Illuminate\Http\JsonResponse;

class QuizAttemptController extends Controller
{
    public function __construct(private readonly QuizService $quizzes) {}

    /**
     * 201 for a new attempt; 200 when the same attempt was sent again and the
     * stored result is returned (`resent: true`).
     */
    public function store(QuizAttemptRequest $request, int $courseId, int $lessonId): JsonResponse
    {
        $result = $this->quizzes->submit(
            $request->user(),
            $courseId,
            $lessonId,
            (int) $request->validated('attempt_no'),
            (array) $request->validated('answers'),
        );

        return response()->json(['data' => $result], $result['resent'] ? 200 : 201);
    }
}
