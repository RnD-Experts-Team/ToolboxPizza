<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One quiz attempt.
 *
 *   attempt_no: the next attempt (GET my/courses/{id} says which:
 *               `next_attempt_no`). Re-sending the same number after a
 *               timeout returns the stored result.
 *   answers:    {question_id: [option_id, ...]} - an unanswered question may
 *               be left out (it scores 0).
 */
class QuizAttemptRequest extends FormRequest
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
            'attempt_no' => ['required', 'integer', 'min:1', 'max:255'],
            'answers' => ['present', 'array', 'max:100'],
            'answers.*' => ['array', 'max:10'],
            'answers.*.*' => ['integer'],
        ];
    }
}
