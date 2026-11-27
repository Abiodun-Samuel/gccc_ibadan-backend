<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Admin: what an adult said about the hangout (`feedback`). Empty or null
 * clears it.
 */
class SaveHangoutFeedbackRequest extends FormRequest
{
    public const MAX_LENGTH = 2000;

    public function authorize(): bool
    {
        return true; // Admins only, by the route's middleware.
    }

    public function rules(): array
    {
        return [
            'feedback' => ['present', 'nullable', 'string', 'max:' . self::MAX_LENGTH],
        ];
    }

    public function messages(): array
    {
        return [
            'feedback.present' => 'Send the feedback, or leave it empty to clear it.',
            'feedback.string'  => 'Feedback must be text.',
            'feedback.max'     => 'Feedback can be at most ' . number_format(self::MAX_LENGTH) . ' characters.',
        ];
    }

    /** The feedback, trimmed; null when it's empty. */
    public function feedback(): ?string
    {
        $feedback = trim((string) $this->validated('feedback'));

        return $feedback === '' ? null : $feedback;
    }
}
