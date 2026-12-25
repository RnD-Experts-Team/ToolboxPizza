<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\CourseEnrollmentSource;
use App\Services\Courses\CourseReportQueryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for a course report and its export (the same ones, so the file is
 * exactly the table on screen).
 */
class CourseReportRequest extends FormRequest
{
    /**
     * pizzasys has already authorised the route (`view course reports`).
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
            // `overdue` is not a stored status: open and past due.
            // One kind at a time: assigned (default - what this report always
            // was) or self (started from the course library, no due date).
            'source' => ['sometimes', Rule::enum(CourseEnrollmentSource::class)],
            // `overdue` needs a due date: assigned only.
            'status' => ['sometimes', 'nullable', Rule::in(CourseReportQueryService::STATUS_FILTERS),
                Rule::notIn($this->input('source') === CourseEnrollmentSource::Self_->value ? ['overdue'] : [])],
            'store' => ['sometimes', 'nullable', 'string', 'max:20'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(array_keys(CourseReportQueryService::SORTS))],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ];
    }
}
