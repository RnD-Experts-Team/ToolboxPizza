<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class CourseAudienceRequest extends FormRequest
{
    /**
     * pizzasys has already authorised the route (`manage courses` or
     * `view course reports` - it also finds a person for the reports).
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
            // People are listed only when searched for, 2+ characters.
            'search' => ['sometimes', 'nullable', 'string', 'min:2', 'max:100'],
        ];
    }
}
