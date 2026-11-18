<?php

use App\Http\Controllers\Api\BotController;
use App\Http\Controllers\Api\DemoController;
use App\Http\Controllers\Api\FlowController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Chat\BotController as ChatBotController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    Route::get('/bots', [BotController::class, 'index']);
    Route::post('/bots', [BotController::class, 'store']);
    Route::patch('/bots/{bot}', [BotController::class, 'update']);
    Route::post('/bots/{bot}/train', [BotController::class, 'train']);

    Route::post('/bots/{bot}/flows', [FlowController::class, 'store']);
    Route::put('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'update']);
    Route::delete('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'destroy']);
    Route::post('/bots/{bot}/flows/{flowKey}/publish', [FlowController::class, 'publish']);

    // 처음 데이터로 되돌리기 — 로컬에서만
    Route::post('/demo/reset', [DemoController::class, 'reset']);
});

// 챗봇 페이지(고객 화면) 전용 — 공개된 것만 읽는다
Route::prefix('chat/v1')->group(function (): void {
    Route::get('/bots', [ChatBotController::class, 'index']);
    Route::get('/bots/{bot}', [ChatBotController::class, 'show']);
});
