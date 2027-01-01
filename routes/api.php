<?php

use App\Http\Controllers\Api\ActivationApiController;
use App\Http\Controllers\Api\RegistrationApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('registration')->middleware('throttle:10,1')->group(function () {
    Route::post('/request', [RegistrationApiController::class, 'request']);
});

Route::prefix('activation')->middleware('throttle:60,1')->group(function () {
    Route::post('/request', [ActivationApiController::class, 'requestActivation']);
    Route::match(['get', 'post'], '/status/{requestId}', [ActivationApiController::class, 'checkStatus']);
    Route::post('/validate', [ActivationApiController::class, 'validateLicense']);
});

// Same handlers, versioned path. HMS currently calls /api/activation.
Route::prefix('v2/activation')->middleware('throttle:60,1')->group(function () {
    Route::post('/request', [ActivationApiController::class, 'requestActivation']);
    Route::match(['get', 'post'], '/status/{requestId}', [ActivationApiController::class, 'checkStatus']);
    Route::post('/validate', [ActivationApiController::class, 'validateLicense']);
});
