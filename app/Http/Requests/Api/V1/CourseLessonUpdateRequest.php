<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A partial lesson update. The type never changes.
 *
 * questions: a whole-list replace, refused after the first attempt (QUIZ_LOCKED).
 * upload_uuid: a complete upload that replaces the video, refused once anyone
 *              started watching (LESSON_HAS_PROGRESS).
 *
 * Fields that belong to the other lesson type are refused by CourseService,
 * which knows the lesson's type.
 */
class CourseLessonUpdateRequest extends FormRequest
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
        return [
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'is_required' => ['sometimes', 'boolean'],
        ]
            + CourseLessonStoreRequest::quizSettingRules()
            + CourseLessonStoreRequest::questionRules(required: false)
            + CourseLessonStoreRequest::videoRules(required: false);
    }
}
