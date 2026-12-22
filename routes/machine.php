<?php

use App\Http\Controllers\MachineController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/payments/{driver}', [MachineController::class, 'payment'])
    ->middleware('throttle:payment-webhook')->name('webhooks.payment');
Route::post('/webhooks/pos/{publicId}', [MachineController::class, 'pos'])
    ->middleware('throttle:pos-api')->name('webhooks.pos');

Route::prefix('/api/v1/pos')->middleware('throttle:pos-api')->group(function () {
    Route::get('/ping', [MachineController::class, 'ping']);
    Route::post('/orders', [MachineController::class, 'store']);
    Route::get('/orders/{externalId}', [MachineController::class, 'show']);
    Route::post('/orders/{externalId}/status', [MachineController::class, 'status']);
});
