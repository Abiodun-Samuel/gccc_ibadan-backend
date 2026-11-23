<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Admin: turn the hangout's registration switches on or off (one or both). */
class UpdateHangoutSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Admins only, by the route's middleware.
    }

    public function rules(): array
    {
        return [
            'new_registrations_open' => ['required_without:children_can_be_added', 'boolean'],
            'children_can_be_added'  => ['required_without:new_registrations_open', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'new_registrations_open.required_without' => 'Say whether new people can register, or whether members can add children.',
            'children_can_be_added.required_without'  => 'Say whether new people can register, or whether members can add children.',
            'new_registrations_open.boolean'          => 'New registrations can only be on or off.',
            'children_can_be_added.boolean'           => 'Adding children can only be on or off.',
        ];
    }

    /** The switches sent, as true or false. */
    public function changes(): array
    {
        return array_map(fn($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN), $this->validated());
    }
}
