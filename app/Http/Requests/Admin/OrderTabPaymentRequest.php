<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesPaymentLines;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One « encaissement » on a customer's note (client request, 2026-11-28): one or more lines
 * (mixed payment); what is due is checked by OrderTab::settle() under a lock.
 */
class OrderTabPaymentRequest extends FormRequest
{
    use ValidatesPaymentLines;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePaymentLines();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->paymentLineRules(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->paymentLineMessages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->paymentLineAttributes();
    }
}
