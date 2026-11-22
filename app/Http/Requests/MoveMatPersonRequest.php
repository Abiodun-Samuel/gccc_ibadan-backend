<?php

namespace App\Http\Requests;

use App\Services\MatService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Admin: moving someone to another mat (`mat_id`), or to a new mat (`mat_id` null).
 */
class MoveMatPersonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Admin routes only
    }

    public function rules(): array
    {
        return [
            'mat_id' => ['present', 'nullable', 'integer', 'exists:hangout_mats,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'mat_id.present' => 'Choose a mat.',
            'mat_id.exists'  => MatService::MAT_GONE,
        ];
    }
}
