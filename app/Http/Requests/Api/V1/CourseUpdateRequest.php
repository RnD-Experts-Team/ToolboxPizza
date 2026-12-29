<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CourseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A partial update: every field is optional, and only the ones sent change.
 *
 *  status:       publish / archive / restore (the legal moves are CourseStatus's)
 *  lesson_order: every live lesson id of the course, in the new order
 *  remove_cover: true drops the cover (send `cover` instead to replace it)
 */
class CourseUpdateRequest extends FormRequest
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
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'cover' => CourseStoreRequest::coverRules(),
            'course_type_id' => CourseStoreRequest::courseTypeRules(),
            // Ignored when a new `cover` is sent in the same request.
            'remove_cover' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'public_in_order' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::enum(CourseStatus::class)],
            // Exact-set checks (missing / unknown / repeated ids) happen in
            // CourseService so they come back as LESSON_ORDER_MISMATCH.
            'lesson_order' => ['sometimes', 'array', 'min:1', 'max:500'],
            'lesson_order.*' => ['integer'],
        ];
    }
}
