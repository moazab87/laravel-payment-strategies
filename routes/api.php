<?php

use App\Http\PaymentController;
use Illuminate\Support\Facades\Route;

Route::post('/payments', [PaymentController::class, 'initiate']);
Route::post('/payments/{payment}/inquire', [PaymentController::class, 'inquire'])->whereUuid('payment');
Route::post('/webhooks/{provider}', [PaymentController::class, 'webhook'])->where('provider', '[a-z]{1,32}');
