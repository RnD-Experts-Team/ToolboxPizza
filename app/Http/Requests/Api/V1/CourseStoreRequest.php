<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A new course always starts as a draft; lessons are added afterwards.
 */
class CourseStoreRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'cover' => self::coverRules(),
            'course_type_id' => self::courseTypeRules(),
            // In the course library (anyone can start it), and whether its
            // lessons unlock in order for those people.
            'is_public' => ['sometimes', 'boolean'],
            'public_in_order' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Shared with CourseUpdateRequest. Optional; null clears it. A deleted
     * type can only be kept, not newly picked (checked in CourseService, so a
     * form that posts every field does not fail on a course's old type).
     *
     * @return array<int, mixed>
     */
    public static function courseTypeRules(): array
    {
        return ['sometimes', 'nullable', 'integer', 'exists:course_types,id'];
    }

    /**
     * Shared with CourseUpdateRequest. Raster images only: an SVG can carry
     * script, and covers are served from the public disk.
     *
     * @return array<int, string>
     */
    public static function coverRules(): array
    {
        return ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];
    }
}
