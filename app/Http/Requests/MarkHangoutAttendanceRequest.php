<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Admin, on the day: mark someone present or not (`present`). For an adult,
 * `with_children` marks the children on their registration the same way.
 */
class MarkHangoutAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Admins only, by the route's middleware.
    }

    public function rules(): array
    {
        return [
            'present'       => ['required', 'boolean'],
            'with_children' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'present.required'      => 'Say whether they’re present.',
            'present.boolean'       => 'Present can only be yes or no.',
            'with_children.boolean' => 'With their children can only be yes or no.',
        ];
    }
}
