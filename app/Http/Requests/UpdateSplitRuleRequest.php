<?php

namespace App\Http\Requests;

use App\Support\MoneyAmount;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSplitRuleRequest extends FormRequest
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
            'allocation_type' => ['required', Rule::in(['fixed', 'percentage'])],
            'amount' => [
                'nullable',
                'required_if:allocation_type,fixed',
                'prohibited_unless:allocation_type,fixed',
                'string',
                'regex:/^\d{1,12}(?:\.\d{1,2})?$/',
            ],
            'percentage' => [
                'nullable',
                'required_if:allocation_type,percentage',
                'prohibited_unless:allocation_type,percentage',
                'string',
                'regex:/^\d{1,3}(?:\.\d{1,2})?$/',
            ],
            'priority' => ['required', 'integer', 'min:1', 'max:10'],
            'status' => ['sometimes', Rule::in(['active', 'paused'])],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (
                    $this->input('allocation_type') === 'fixed'
                    && $this->filled('amount')
                    && ! $validator->errors()->has('amount')
                ) {
                    if (MoneyAmount::toMinorUnits((string) $this->input('amount')) < 1) {
                        $validator->errors()->add('amount', 'The fixed amount must be greater than zero.');
                    }
                }

                if (
                    $this->input('allocation_type') === 'percentage'
                    && $this->filled('percentage')
                    && ! $validator->errors()->has('percentage')
                ) {
                    $basisPoints = MoneyAmount::toBasisPoints((string) $this->input('percentage'));

                    if ($basisPoints < 1 || $basisPoints > 10000) {
                        $validator->errors()->add('percentage', 'Enter a percentage greater than zero and no more than 100.');
                    }
                }
            },
        ];
    }
}
