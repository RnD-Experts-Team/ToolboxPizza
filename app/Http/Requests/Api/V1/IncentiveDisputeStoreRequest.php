<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Attachment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the shape. Whether the week is published and open, and whether each
 * metric can be disputed, are decided in IncentiveDisputeService - so an empty
 * `metrics` reaches it and comes back as NO_METRICS. There is deliberately no
 * snapshot and no submitter here: both come from the server.
 */
class IncentiveDisputeStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'week_start' => ['required', 'date_format:Y-m-d'],
            'metrics' => ['present', 'array', 'max:20'],
            'metrics.*' => ['string', 'max:64'],
            'explanation' => ['required', 'string', 'max:5000'],
            'files' => ['nullable', 'array', 'max:'.Attachment::maxPerRequest()],
            'files.*' => Attachment::fileRules(),
        ];
    }

    public function messages(): array
    {
        return ['explanation.required' => 'Explain why these points should be returned.'];
    }
}
