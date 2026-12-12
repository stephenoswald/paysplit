<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCollectionAccountOnboardingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $accountNumber = $this->input('account_number');
        $bvn = $this->input('bvn');

        $this->merge([
            'account_number' => is_string($accountNumber) ? preg_replace('/\s+/', '', $accountNumber) : $accountNumber,
            'bvn' => is_string($bvn) ? preg_replace('/\s+/', '', $bvn) : $bvn,
        ]);
    }

    public function validationData(): array
    {
        return array_merge(parent::validationData(), [
            'idempotency_key' => $this->header('Idempotency-Key'),
        ]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'account_number' => ['required', 'string', 'regex:/^\d{10}$/'],
            'bvn' => ['required', 'string', 'regex:/^\d{11}$/'],
            'bank_code' => ['required', 'string', 'regex:/^[0-9]{2,8}$/'],
            'consent' => ['accepted'],
        ];
    }
}
