<?php

namespace App\Http;

use App\Payments\MockScenario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class InitiatePaymentRequest extends FormRequest
{
    public function validationData(): array
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();

        return ['idempotency_key' => $this->header('Idempotency-Key')] + $body;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._-]{1,128}\z/'],
            'provider' => ['required', 'string', 'max:32'],
            'amount_minor' => ['required', 'integer:strict', 'between:1,1000000'],
            'currency' => ['required', 'string', 'in:USD'],
            'scenario' => ['sometimes', 'required', Rule::enum(MockScenario::class)],
        ];
    }
}
