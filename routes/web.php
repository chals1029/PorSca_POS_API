<?php

use App\Http\Controllers\Dev\LocalQrSimulatorController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => 'porsca-api',
        'version' => 'v1',
        'health' => '/api/v1/health',
    ]);
});

Route::get('/dev/qr', [LocalQrSimulatorController::class, 'index']);
Route::get('/dev/qr/paymongo/{payment}', [LocalQrSimulatorController::class, 'paymongoSimulator']);
Route::post('/dev/qr/{payment}', [LocalQrSimulatorController::class, 'settle']);
Route::get('/dev/qr/pay/{payment}', [LocalQrSimulatorController::class, 'payPage']);
Route::post('/dev/qr/pay/{payment}', [LocalQrSimulatorController::class, 'paySubmit']);
