<?php

namespace App\Http;

use App\Payments\MockScenario;
use App\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentController
{
    public function __construct(private readonly PaymentService $payments) {}

    public function initiate(InitiatePaymentRequest $request): JsonResponse
    {
        $input = $request->validated();
        $result = $this->payments->initiate(
            $input['idempotency_key'],
            $input['provider'],
            $input['amount_minor'],
            $input['currency'],
            MockScenario::from($input['scenario'] ?? MockScenario::Approve->value),
        );

        return response()->json(['data' => $result['payment']], $result['created'] ? 201 : 200);
    }

    public function inquire(string $payment): JsonResponse
    {
        return response()->json(['data' => $this->payments->inquire($payment)]);
    }

    public function webhook(Request $request, string $provider): JsonResponse
    {
        return response()->json(['data' => $this->payments->webhook(
            $provider,
            $request->getContent(),
            $request->header('X-Mock-Signature'),
        )]);
    }
}
