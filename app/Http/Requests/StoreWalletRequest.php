<?php

namespace App\Http\Requests;

use App\Support\MoneyAmount;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'category' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:1000'],
            'target_amount' => ['nullable', 'string', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $targetAmount = $this->input('target_amount');

                if ($validator->errors()->has('target_amount') || $targetAmount === null || $targetAmount === '') {
                    return;
                }

                if (MoneyAmount::toMinorUnits((string) $targetAmount) < 1) {
                    $validator->errors()->add('target_amount', 'The target amount must be greater than zero.');
                }
            },
        ];
    }
}
