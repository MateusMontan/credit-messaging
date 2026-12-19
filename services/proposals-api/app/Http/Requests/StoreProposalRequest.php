<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_document' => ['required', 'string', 'regex:/^\d{11}$|^\d{14}$/'],
            'customer_email' => ['required', 'email', 'max:255'],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'term_months' => ['required', 'integer', 'min:1', 'max:120'],
        ];
    }
}
