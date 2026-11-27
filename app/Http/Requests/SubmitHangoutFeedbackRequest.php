<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Public: a member tells us how the hangout went, from their own
 * registration (the email and phone number it was registered with).
 */
class SubmitHangoutFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'email'        => ['required', 'string', 'email', 'max:255'],
            'phone_number' => ['required', 'string', 'max:25'],
            'feedback'     => ['required', 'string', 'max:' . SaveHangoutFeedbackRequest::MAX_LENGTH],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required'        => 'Enter the email you registered with.',
            'email.email'           => 'Enter a valid email address.',
            'phone_number.required' => 'Enter the phone number you registered with.',
            'feedback.required'     => 'Tell us how your day went.',
            'feedback.max'          => 'Feedback can be at most ' . number_format(SaveHangoutFeedbackRequest::MAX_LENGTH) . ' characters.',
        ];
    }

    /** The feedback, trimmed. */
    public function feedback(): string
    {
        return trim((string) $this->validated('feedback'));
    }
}
