<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What the player watched since its last report.
 *
 *   segments: [[start, end], ...] in seconds of the video (fractions fine).
 *             EMPTY on the "play started" report - that starts the clock.
 *   position: where the player is now (the resume point).
 *
 * Only the shape is checked here. Whether the seconds COUNT (no jumping ahead,
 * no faster than real time) is LessonProgressService's job, and refused
 * seconds are reported back, never an error.
 */
class LessonProgressRequest extends FormRequest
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
            'segments' => ['present', 'array', 'max:50'],
            'segments.*' => ['array', 'size:2'],
            'segments.*.*' => ['numeric', 'min:0', 'max:86400'],
            'position' => ['required', 'numeric', 'min:0', 'max:86400'],
        ];
    }
}
