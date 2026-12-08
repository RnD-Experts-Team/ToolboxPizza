<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CourseLessonType;
use App\Enums\QuizQuestionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds a lesson to a course.
 *
 * video: names a COMPLETE upload (`upload_uuid`, from POST media/video/uploads);
 *        its assembled file becomes the lesson's video.
 * quiz:  carries its questions; more can replace them later until the first
 *        attempt (QUIZ_LOCKED).
 *
 * The SHAPE is checked here. What only makes sense per question - a single
 * choice with exactly one right answer, a multiple choice with at least one -
 * comes back from CourseService as QUIZ_INVALID with the question's index.
 */
class CourseLessonStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->input('type');

        $rules = [
            'type' => ['required', Rule::enum(CourseLessonType::class)],
            'title' => ['required', 'string', 'max:200'],
            'is_required' => ['sometimes', 'boolean'],
        ];

        if ($type === CourseLessonType::Video->value) {
            return $rules + self::videoRules(required: true) + [
                'pass_percent' => ['prohibited'],
                'max_attempts' => ['prohibited'],
                'questions' => ['prohibited'],
            ];
        }

        if ($type === CourseLessonType::Quiz->value) {
            return $rules + self::quizSettingRules() + self::questionRules(required: true) + [
                'upload_uuid' => ['prohibited'],
            ];
        }

        return $rules;
    }

    /**
     * The COMPLETE upload that becomes this lesson's video (POST media/video/uploads
     * and its chunks). Its file name, duration and size in pixels were given when
     * the upload started, so only its uuid travels here.
     *
     * @return array<string, mixed>
     */
    public static function videoRules(bool $required): array
    {
        return [
            'upload_uuid' => [$required ? 'required' : 'sometimes', 'uuid'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function quizSettingRules(): array
    {
        return [
            'pass_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function questionRules(bool $required): array
    {
        return [
            'questions' => [$required ? 'required' : 'sometimes', 'array', 'min:1', 'max:100'],
            'questions.*.type' => ['required', Rule::enum(QuizQuestionType::class)],
            'questions.*.text' => ['required', 'string', 'max:2000'],
            'questions.*.points' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'questions.*.options' => ['required', 'array', 'min:2', 'max:10'],
            'questions.*.options.*.text' => ['required', 'string', 'max:1000'],
            'questions.*.options.*.is_correct' => ['required', 'boolean'],
        ];
    }
}
