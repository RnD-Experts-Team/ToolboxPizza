<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseLessonStoreRequest;
use App\Http\Requests\Api\V1\CourseLessonUpdateRequest;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Services\Courses\CourseQueryService;
use App\Services\Courses\CourseService;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A course's lessons (`manage courses`). A lesson that is not in this course,
 * or was removed, is a 404.
 */
class CourseLessonController extends Controller
{
    public function __construct(
        private readonly CourseService $courses,
        private readonly CourseQueryService $reader,
        private readonly CourseVideoTranscodeService $transcoding,
    ) {}

    public function store(CourseLessonStoreRequest $request, int $courseId): JsonResponse
    {
        $lesson = $this->courses->addLesson(
            Course::query()->findOrFail($courseId),
            $request->user(),
            $request->validated(),
        );

        return response()->json(['data' => $this->present($lesson, $request)], 201);
    }

    public function update(CourseLessonUpdateRequest $request, int $courseId, int $lessonId): JsonResponse
    {
        $lesson = $this->courses->updateLesson(
            $this->find($courseId, $lessonId),
            $request->user(),
            $request->validated(),
        );

        return response()->json(['data' => $this->present($lesson, $request)]);
    }

    public function destroy(int $courseId, int $lessonId): Response
    {
        $this->courses->removeLesson($this->find($courseId, $lessonId));

        return response()->noContent();
    }

    /**
     * Asks the transcoding server again for a video lesson's qualities (after
     * `failed`, or to redo them). Refused while a request is still running.
     */
    public function transcode(Request $request, int $courseId, int $lessonId): JsonResponse
    {
        $lesson = $this->find($courseId, $lessonId);
        $this->transcoding->retry($lesson);

        return response()->json(['data' => $this->present($lesson, $request)], 202);
    }

    private function find(int $courseId, int $lessonId): CourseLesson
    {
        return CourseLesson::query()->where('course_id', $courseId)->findOrFail($lessonId);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CourseLesson $lesson, Request $request): array
    {
        return $this->reader->presentLesson($lesson->fresh(['video.qualities', 'questions.options']), $request->user());
    }
}
