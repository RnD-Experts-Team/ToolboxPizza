<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Starts a chunked video upload. The server answers with the upload uuid and
 * the chunk size to use - the frontend never makes either up.
 *
 * duration_seconds / width / height are what the admin's browser read from the
 * file (there is no ffprobe on the server); they are kept with the upload and
 * used when the lesson is created.
 */
class CourseVideoUploadStartRequest extends FormRequest
{
    /**
     * pizzasys has already authorised the route (`manage courses`).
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
            'total_chunks' => ['required', 'integer', 'min:1', 'max:'.CourseVideoUploadService::MAX_CHUNKS],
            'total_size' => ['required', 'integer', 'min:1'],
            // MP4 only, by decision. The bytes are checked again with finfo
            // once assembled - the name alone proves nothing.
            'file_name' => ['required', 'string', 'max:255', 'regex:/\.mp4$/i'],
            // Over 0 and at most 6 hours: the only check possible on a number the browser reports.
            'duration_seconds' => ['required', 'integer', 'min:1', 'max:21600'],
            'width' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'height' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['file_name.regex' => 'Only MP4 videos can be uploaded.'];
    }
}
