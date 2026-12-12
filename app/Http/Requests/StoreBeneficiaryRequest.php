<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreBeneficiaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $accountNumber = $this->input('account_number');

        if (is_string($accountNumber)) {
            $this->merge([
                'account_number' => preg_replace('/\s+/', '', $accountNumber),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'max:50'],
            'bank_name' => ['required', 'string', 'max:120'],
            'bank_code' => ['nullable', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'min:6', 'max:34', 'regex:/^[A-Za-z0-9]+$/'],
            'account_name' => ['nullable', 'string', 'max:150'],
            'narration' => ['nullable', 'string', 'max:140'],
        ];
    }
}
