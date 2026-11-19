<?php

use App\Http\Middleware\BlockWritesInReadOnlyDemo;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 읽기 전용 데모에서는 바꾸는 요청을 서버가 거절한다(끄면 아무 일도 하지 않는다)
        $middleware->api(append: [BlockWritesInReadOnlyDemo::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // API 의 오류는 상태 코드와 사람이 읽을 문장으로 돌려준다(프레임워크의 영어 문장 · 모델 이름 · 스택 추적을 내보내지 않는다)
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            return $request->is('api/*') ? response()->json(['message' => '요청한 것을 찾을 수 없습니다.'], 404) : null;
        });
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $messages = collect($exception->errors())->flatten();
            $rest = $messages->count() - 1;

            return response()->json(['message' => $messages->first().($rest > 0 ? " (외 {$rest}건)" : ''), 'errors' => $exception->errors()], $exception->status);
        });
    })->create();
