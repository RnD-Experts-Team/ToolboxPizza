<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CourseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CourseIndexRequest extends FormRequest
{
    /**
     * pizzasys has already authorised the route (`manage courses` or
     * `view course reports` - the list is also the reports overview).
     */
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
            'status' => ['sometimes', 'nullable', Rule::enum(CourseStatus::class)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            // A store CODE ("03795-00001"): counts only that store's people,
            // and lists only courses assigned to someone there.
            'store' => ['sometimes', 'nullable', 'string', 'max:20'],
            'course_type_id' => ['sometimes', 'nullable', 'integer'],
            // true = only courses in the library, false = only the others.
            'public' => ['sometimes', 'nullable', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
