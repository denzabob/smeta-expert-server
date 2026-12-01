<?php

use App\Domain\Crypto\CryptoController;
use App\Domain\Crypto\RequireCryptoSession;
use Illuminate\Support\Facades\Route;

Route::prefix('crypto')->middleware(RequireCryptoSession::class)->group(function () {
    Route::get('entitlements', [CryptoController::class, 'entitlements']);
    Route::post('operations/reserve', [CryptoController::class, 'reserve'])->middleware('throttle:30,1,crypto-reserve');

    Route::prefix('operations/{operation}')->whereUuid('operation')->middleware('throttle:180,1,crypto-operation')->group(function () {
        Route::post('start', [CryptoController::class, 'start']);
        Route::post('settle', [CryptoController::class, 'settle']);
        Route::post('cancel', [CryptoController::class, 'cancel']);
    });
});
