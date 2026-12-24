<?php

use App\Http\Controllers\MpesaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::post('/payments/stk-push', [MpesaController::class, 'stkPush'])
    ->name('mpesa.stk_push');

Route::post('/payments/callbacks/stk', [MpesaController::class, 'stkPushCallback'])
    ->name('mpesa.stk_callback');

Route::post('/payments/callbacks/c2b/validation', [MpesaController::class, 'c2bValidation'])
    ->name('mpesa.c2b_validation');

Route::post('/payments/callbacks/c2b/confirmation', [MpesaController::class, 'c2bConfirmation'])
    ->name('mpesa.c2b_confirmation');
