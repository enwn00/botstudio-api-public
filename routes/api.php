<?php

use App\Http\Controllers\Api\BotController;
use App\Http\Controllers\Api\FlowController;
use App\Http\Controllers\Api\HealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    Route::get('/bots', [BotController::class, 'index']);
    Route::post('/bots', [BotController::class, 'store']);
    Route::patch('/bots/{bot}', [BotController::class, 'update']);

    Route::post('/bots/{bot}/flows', [FlowController::class, 'store']);
    Route::put('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'update']);
    Route::delete('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'destroy']);
    Route::post('/bots/{bot}/flows/{flowKey}/publish', [FlowController::class, 'publish']);
});
