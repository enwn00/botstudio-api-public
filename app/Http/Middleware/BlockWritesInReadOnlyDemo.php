<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 읽기 전용 데모(config demo.read_only)에서 바꾸는 요청을 막는다.
 * 화면이 단추를 숨기는 것과 별개로 서버가 거절한다 — 화면을 거치지 않고 API 를 직접 불러도 바뀌지 않는다.
 */
class BlockWritesInReadOnlyDemo
{
    public const MESSAGE = '읽기 전용 데모에서는 바꿀 수 없습니다. 보기와 테스트 대화만 됩니다.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('demo.read_only') || $request->isMethodSafe() || $this->isPreview($request)) {
            return $next($request);
        }

        return response()->json(['message' => self::MESSAGE], 403);
    }

    /** 미리보기는 저장하지 않고 대화 실행 서비스의 엔진으로 돌려 보기만 한다 — 읽기 전용에서도 된다. */
    private function isPreview(Request $request): bool
    {
        return $request->isMethod('POST') && $request->is('api/v1/bots/*/preview/*');
    }
}
