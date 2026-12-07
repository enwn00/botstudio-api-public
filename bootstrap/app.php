<?php

use App\Http\Middleware\BlockWritesInReadOnlyDemo;
use App\Http\Middleware\RequireAdminLogin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 관리자 로그인을 세션 쿠키로 한다 — API 묶음에도 쿠키 · 세션과 요청 위조 방지를 건다.
        // 관리자 페이지는 같은 주소(/api)로 들어오므로 쿠키가 그대로 실리고, 브라우저가 알려 주는 출처(Sec-Fetch-Site)나 토큰으로 위조를 가린다.
        // 읽기 전용 데모에서는 바꾸는 요청을 서버가 거절한다(끄면 아무 일도 하지 않는다)
        $middleware->api(
            prepend: [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, PreventRequestForgery::class],
            append: [BlockWritesInReadOnlyDemo::class],
        );
        $middleware->alias(['admin' => RequireAdminLogin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 오류를 기록하거나 되돌려 줄 때 키 칸은 싣지 않는다(AI 봇 만들기의 Claude 키)
        $exceptions->dontFlash(['key', 'anthropic_key', 'password', 'password_confirmation', 'current_password']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // API 의 오류는 상태 코드와 사람이 읽을 문장으로 돌려준다(프레임워크의 영어 문장 · 모델 이름 · 스택 추적을 내보내지 않는다)
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            return $request->is('api/*') ? response()->json(['message' => '요청한 것을 찾을 수 없습니다.'], 404) : null;
        });
        // 요청 위조 방지에 걸린 요청(세션이 끝났거나 다른 사이트에서 온 요청)
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            return $exception->getStatusCode() === 419 && $request->is('api/*')
                ? response()->json(['message' => '요청을 확인할 수 없습니다. 화면을 새로 고친 뒤 다시 해 주세요.'], 419)
                : null;
        });
        // DB 가 끊기거나 쿼리가 실패해도 응답에는 원문(SQL · 접속 주소 · 세션 id)을 싣지 않는다 — 개발 설정(APP_DEBUG)이어도 같다. 원문은 기록에만 남는다
        $exceptions->render(function (QueryException|PDOException $exception, Request $request) {
            return $request->is('api/*') ? response()->json(['message' => '데이터베이스에 잠시 닿지 않습니다. 잠시 뒤 다시 해 주세요.'], 503) : null;
        });
        // 로그인 · 인증 응답은 어떤 오류여도 원문을 싣지 않는다(로그인 화면이 message 를 그대로 보여 준다)
        $exceptions->render(function (Throwable $exception, Request $request) {
            $handled = $exception instanceof HttpExceptionInterface || $exception instanceof HttpResponseException
                || $exception instanceof ValidationException || $exception instanceof AuthenticationException;
            if (! $request->is('api/v1/auth/*') || $handled) {
                return null;
            }

            return response()->json(['message' => '로그인을 처리하지 못했습니다. 잠시 뒤 다시 해 주세요.'], 500);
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
