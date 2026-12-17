<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/** `?month=Y-m`; the current month when omitted. */
class IncentiveMonthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
        ];
    }

    public function month(): string
    {
        return (string) ($this->validated('month') ?? now()->format('Y-m'));
    }
}
