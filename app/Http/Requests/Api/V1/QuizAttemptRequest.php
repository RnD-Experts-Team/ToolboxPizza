<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One quiz attempt: the answers only - {question_id: [option_id, ...]}. An
 * unanswered question may be left out (it scores 0). The server numbers the
 * attempt; a double click or a retry within a few seconds returns the same
 * attempt instead of using up another.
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
            'answers' => ['present', 'array', 'max:100'],
            'answers.*' => ['array', 'max:10'],
            'answers.*.*' => ['integer'],
        ];
    }
}
