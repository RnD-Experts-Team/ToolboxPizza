<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * HQ's edit of one person's enrollment. Both fields optional.
 */
class CourseEnrollmentUpdateRequest extends FormRequest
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
            // Re-arms the due-soon and overdue reminders.
            'due_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:today'],
            // One more attempt at that quiz (must be a quiz of this course).
            'extra_attempt_lesson_id' => ['sometimes', 'integer'],
        ];
    }
}
