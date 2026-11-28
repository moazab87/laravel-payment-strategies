<?php

use App\Payments\PaymentException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php')
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->dontReport(PaymentException::class);

        $exceptions->render(fn (PaymentException $error) => response()->json([
            'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()],
        ], $error->httpStatus));

        $exceptions->render(fn (ValidationException $error) => response()->json([
            'error' => [
                'code' => 'invalid_request',
                'message' => 'The payment request failed validation.',
                'fields' => $error->errors(),
            ],
        ], 422));
    })
    ->create();
