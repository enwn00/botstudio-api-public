<?php

use App\Http\Controllers\Api\AiAgentController;
use App\Http\Controllers\Api\AiBuilderMaterialController;
use App\Http\Controllers\Api\AiBuilderRunController;
use App\Http\Controllers\Api\AiBuilderSettingsController;
use App\Http\Controllers\Api\AiDraftController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BotController;
use App\Http\Controllers\Api\BotLogoController;
use App\Http\Controllers\Api\ContextController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\DemoController;
use App\Http\Controllers\Api\EvalController;
use App\Http\Controllers\Api\FlowController;
use App\Http\Controllers\Api\FlowVersionController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\KnowledgeController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\PreviewController;
use App\Http\Controllers\Api\RegressionController;
use App\Http\Controllers\Api\ReleaseController;
use App\Http\Middleware\AuthenticateAiAgent;
use App\Http\Middleware\RequireAiAgentConfirmed;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    // 로그인 — 지금 누구인지, 들어가기, 나가기
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // 아래는 로그인해야 쓴다(읽기 전용 데모는 로그인 없이 보기만)
    Route::middleware('admin')->group(function (): void {
        Route::get('/bots', [BotController::class, 'index']);
        Route::post('/bots', [BotController::class, 'store']);
        Route::patch('/bots/{bot}', [BotController::class, 'update']);
        Route::post('/bots/{bot}/train', [BotController::class, 'train']);
        Route::get('/ai-builder/settings', [AiBuilderSettingsController::class, 'show']);
        Route::put('/ai-builder/settings', [AiBuilderSettingsController::class, 'update']);
        Route::delete('/ai-builder/key', [AiBuilderSettingsController::class, 'destroyKey']);
        // AI 봇 만들기 실행 — 시작하면 실행 하나에만 쓰는 토큰을 발급해 대화 실행 서비스에 맡긴다
        Route::post('/bots/{bot}/ai-builder/materials', [AiBuilderMaterialController::class, 'store']);
        Route::get('/bots/{bot}/ai-builder/runs', [AiBuilderRunController::class, 'index']);
        Route::post('/bots/{bot}/ai-builder/runs', [AiBuilderRunController::class, 'store']);
        Route::get('/bots/{bot}/ai-builder/runs/{runId}', [AiBuilderRunController::class, 'show']);
        Route::post('/bots/{bot}/ai-builder/runs/{runId}/confirm', [AiBuilderRunController::class, 'confirm']);
        Route::post('/bots/{bot}/ai-builder/runs/{runId}/messages', [AiBuilderRunController::class, 'message']);
        Route::post('/bots/{bot}/ai-builder/runs/{runId}/stop', [AiBuilderRunController::class, 'stop']);
        // 평가 세트 실행 — 저장된 평가 문장을 서버에서 돌려 정답률과 틀린 문장을 돌려준다
        Route::post('/bots/{bot}/evals/run', [EvalController::class, 'run']);
        Route::get('/bots/{bot}/logo', [BotLogoController::class, 'show']);
        Route::post('/bots/{bot}/logo', [BotLogoController::class, 'store']);
        Route::delete('/bots/{bot}/logo', [BotLogoController::class, 'destroy']);
        Route::get('/bots/{bot}/contexts/usage', [ContextController::class, 'usage']);
        Route::delete('/bots/{bot}/contexts/{name}', [ContextController::class, 'destroy']);

        // 릴리스(공개 스냅샷)가 대화 실행 서비스에 반영됐는지, 못 보낸 것 다시 보내기
        Route::get('/bots/{bot}/release', [ReleaseController::class, 'show']);
        Route::post('/bots/{bot}/release/deliver', [ReleaseController::class, 'deliver']);

        Route::post('/bots/{bot}/flows', [FlowController::class, 'store']);
        Route::put('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'update']);
        Route::delete('/bots/{bot}/flows/{flowKey}', [FlowController::class, 'destroy']);
        Route::post('/bots/{bot}/flows/{flowKey}/publish', [FlowController::class, 'publish']);
        // 공개 판 — 이전 판 목록 · 판 하나 · 이전 판을 초안으로 되돌리기(운영 버전은 그대로, 다시 공개해야 나간다)
        Route::get('/bots/{bot}/flows/{flowKey}/versions', [FlowVersionController::class, 'index']);
        Route::get('/bots/{bot}/flows/{flowKey}/versions/{version}', [FlowVersionController::class, 'show'])->whereNumber('version');
        Route::post('/bots/{bot}/flows/{flowKey}/versions/{version}/restore', [FlowVersionController::class, 'restore'])->whereNumber('version');

        // 대화 단위 회귀 시험 — 봇 테스트에서 저장한 대화. 다시 돌려 견주는 일은 관리자 화면이 미리보기로 한다
        Route::get('/bots/{bot}/regressions', [RegressionController::class, 'index']);
        Route::post('/bots/{bot}/regressions', [RegressionController::class, 'store']);
        Route::put('/bots/{bot}/regressions/{id}', [RegressionController::class, 'update'])->whereNumber('id');
        Route::delete('/bots/{bot}/regressions/{id}', [RegressionController::class, 'destroy'])->whereNumber('id');

        // 지식 문서 — 초안을 고치고 [공개]하면 조각으로 나뉘어 릴리스에 실린다
        Route::get('/bots/{bot}/knowledge', [KnowledgeController::class, 'index']);
        Route::post('/bots/{bot}/knowledge', [KnowledgeController::class, 'store']);
        Route::post('/bots/{bot}/knowledge/upload', [KnowledgeController::class, 'upload']);
        Route::post('/bots/{bot}/knowledge/url', [KnowledgeController::class, 'importUrl']);
        Route::post('/bots/{bot}/knowledge/{docKey}/refetch', [KnowledgeController::class, 'refetch']);
        Route::put('/bots/{bot}/knowledge/{docKey}', [KnowledgeController::class, 'update']);
        Route::delete('/bots/{bot}/knowledge/{docKey}', [KnowledgeController::class, 'destroy']);
        Route::post('/bots/{bot}/knowledge/{docKey}/publish', [KnowledgeController::class, 'publish']);
        Route::get('/bots/{bot}/knowledge/{docKey}/chunks', [KnowledgeController::class, 'chunks']);

        // 말로 만들기 — 문장으로 시나리오 초안 그래프를 만든다(저장하지 않음)
        Route::post('/bots/{bot}/ai/draft', [AiDraftController::class, 'store']);

        // 미리보기 — 관리자 테스트 탭이 공개 전 초안을 대화 실행 서비스의 엔진으로 돌려 본다
        Route::post('/bots/{bot}/preview/sessions', [PreviewController::class, 'start']);
        Route::post('/bots/{bot}/preview/sessions/{sessionId}/input', [PreviewController::class, 'input']);
        Route::delete('/bots/{bot}/preview/sessions/{sessionId}', [PreviewController::class, 'close']);
        Route::post('/bots/{bot}/preview/classify', [PreviewController::class, 'classify']);
        Route::post('/bots/{bot}/preview/knowledge', [PreviewController::class, 'knowledge']);
        Route::post('/bots/{bot}/preview/node', [PreviewController::class, 'node']);
        Route::post('/bots/{bot}/preview/tool', [PreviewController::class, 'tool']);
        Route::post('/bots/{bot}/preview/options', [PreviewController::class, 'options']);
        Route::post('/bots/{bot}/preview/address', [PreviewController::class, 'address']);

        // 대화 기록 — 고객과 실제로 나눈 대화를 대화 실행 서비스에서 읽어 온다(읽기 전용 데모에서는 보여 주지 않는다)
        Route::get('/bots/{bot}/conversations', [ConversationController::class, 'index']);
        Route::get('/bots/{bot}/conversations/stats', [ConversationController::class, 'stats']);
        // 봇 운영 통계(4-ST) — 기간 · 결과 · 시나리오별 수(대화 실행 서비스가 센다. 읽기 전용 데모에서는 보여 주지 않는다)
        Route::get('/bots/{bot}/stats', [ConversationController::class, 'botStats']);
        Route::get('/bots/{bot}/conversations/{sessionId}', [ConversationController::class, 'show']);

        // 대화 턴 지표 — 대화 실행 서비스의 /internal/metrics 를 그대로 넘긴다(읽기 전용 데모에서는 보여 주지 않는다)
        Route::get('/metrics', MetricsController::class);

        // 처음 데이터로 되돌리기 — 로컬에서만. 예시 봇만 다시 넣고 다른 봇은 남긴다(GET 은 확인 창에 보일 목록)
        Route::get('/demo/reset', [DemoController::class, 'plan']);
        Route::post('/demo/reset', [DemoController::class, 'reset']);
    });

    // AI 봇 만들기의 도구 경로 — 대화 실행 서비스가 실행 하나에만 쓰는 토큰(X-AI-Agent-Token)으로만 부른다(AIB-26).
    // 서비스끼리의 호출이라 쿠키 · 세션 · 요청 위조 방지를 걸지 않는다. 공개 · 학습 · 삭제 · 설정 경로는 여기에 없다
    Route::prefix('/ai-agent/bots/{bot}')
        ->middleware(AuthenticateAiAgent::class)
        ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, PreventRequestForgery::class])
        ->group(function (): void {
            Route::get('/', [AiAgentController::class, 'show']);
            Route::get('/knowledge/{docKey}', [AiAgentController::class, 'showDoc']);
            // 읽기 — 시나리오 초안 · 공개 판(판 비교), 저장한 회귀 시험(다시 돌리기는 미리보기 대화로)
            Route::get('/flows/{flowKey}', [AiAgentController::class, 'showFlow']);
            Route::get('/flows/{flowKey}/versions', [FlowVersionController::class, 'index']);
            Route::get('/flows/{flowKey}/versions/{version}', [FlowVersionController::class, 'show'])->whereNumber('version');
            Route::get('/regressions', [RegressionController::class, 'index']);
            // 쓰기 — 관리자가 계획을 확인한 실행만(AIB-12)
            Route::middleware(RequireAiAgentConfirmed::class)->group(function (): void {
                Route::post('/entities', [AiAgentController::class, 'addEntities']);
                Route::post('/intents', [AiAgentController::class, 'addIntents']);
                Route::post('/flows', [AiAgentController::class, 'storeFlow']);
                Route::put('/flows/{flowKey}', [AiAgentController::class, 'updateFlow']);
                Route::post('/knowledge', [AiAgentController::class, 'storeDoc']);
                Route::post('/knowledge/url', [AiAgentController::class, 'importDoc']);
                Route::put('/knowledge/{docKey}', [AiAgentController::class, 'updateDoc']);
                Route::post('/evals', [AiAgentController::class, 'addEvals']);
            });
            Route::post('/evals/run', [AiAgentController::class, 'runEvals']);
            Route::post('/preview/sessions', [PreviewController::class, 'start']);
            Route::post('/preview/sessions/{sessionId}/input', [PreviewController::class, 'input']);
            Route::delete('/preview/sessions/{sessionId}', [PreviewController::class, 'close']);
            Route::post('/preview/classify', [PreviewController::class, 'classify']);
        });
});
