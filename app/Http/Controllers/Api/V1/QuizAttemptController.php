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
     * 201 for a new attempt; 200 when the same answers came again moments
     * later (a double click or a retry) and that attempt is returned
     * (`resent: true`). The server numbers attempts - none is sent.
     */
    public function store(QuizAttemptRequest $request, int $lessonId): JsonResponse
    {
        $result = $this->quizzes->submit(
            $request->user(),
            $lessonId,
            (array) $request->validated('answers'),
        );

        return response()->json(['data' => $result], $result['resent'] ? 200 : 201);
    }
}
