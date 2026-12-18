<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CourseAudience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Assign a course, or preview the assignment with `dry_run: true`.
 *
 *  people:      user_ids
 *  stores:      stores (store codes)
 *  store_roles: roles, optionally limited to stores (no stores = every store)
 */
class CourseAssignmentStoreRequest extends FormRequest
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
            'audience' => ['required', Rule::enum(CourseAudience::class)],

            'user_ids' => ['required_if:audience,people', 'prohibited_unless:audience,people', 'array', 'min:1', 'max:5000'],
            'user_ids.*' => ['integer', 'distinct'],

            'stores' => ['required_if:audience,stores', 'prohibited_if:audience,people', 'array', 'min:1', 'max:1000'],
            'stores.*' => ['string', 'distinct', Rule::exists('stores', 'store_number')->whereNull('deleted_at')],

            'roles' => ['required_if:audience,store_roles', 'prohibited_unless:audience,store_roles', 'array', 'min:1', 'max:100'],
            'roles.*' => ['string', 'max:100', 'distinct'],

            // UTC, like the rest of Toolbox. Today is allowed: "finish today".
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],

            // Whether the newly enrolled people get the course as an announcement. Default true.
            'announce' => ['sometimes', 'boolean'],

            'dry_run' => ['sometimes', 'boolean'],
        ];
    }
}
