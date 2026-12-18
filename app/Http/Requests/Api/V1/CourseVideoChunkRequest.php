<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Http\FormRequest;

class CourseVideoChunkRequest extends FormRequest
{
    /**
     * pizzasys has already authorised the route (`manage courses`).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The cap is the SAME number the frontend is told to use
     * (CourseVideoUploadService::chunkSizeBytes), so a chunk that is too big
     * gets a clear 422 here instead of being silently dropped by PHP.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = (int) ceil(app(CourseVideoUploadService::class)->chunkSizeBytes() / 1024);

        return [
            'chunk' => ['required', 'file', 'max:'.$maxKb],
        ];
    }
}
