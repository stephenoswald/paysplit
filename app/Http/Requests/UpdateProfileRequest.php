<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $countryCode = $this->input('country_code');
        $phoneNumber = $this->input('phone_number');
        $normalized = [];

        if (is_string($countryCode)) {
            $normalized['country_code'] = mb_strtoupper(trim($countryCode));
        }

        if (is_string($phoneNumber)) {
            $normalized['phone_number'] = trim($phoneNumber);
        }

        $this->merge($normalized);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'phone_number' => ['required', 'string', 'max:20', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'expected_salary_day' => ['sometimes', 'nullable', 'integer', 'between:1,31'],
        ];
    }

    public function messages(): array
    {
        return [
            'country_code.regex' => 'Enter a valid two-letter country code, such as NG.',
            'phone_number.regex' => 'Enter your phone number in international format, for example +2348012345678.',
        ];
    }
}
