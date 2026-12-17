<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the shape. Who may cover whom, and whether the month is open, are
 * decided in IncentiveCoverageService. There is deliberately no
 * covered_by_user_id: the coverer is the caller, from the token.
 */
class IncentiveCoverageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'absent_user_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
