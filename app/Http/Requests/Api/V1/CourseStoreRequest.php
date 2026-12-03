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
        ];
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
