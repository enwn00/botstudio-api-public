<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * 읽기 전용 데모(config demo.read_only)에서 바꾸는 요청을 막는다.
 * 화면이 단추를 숨기는 것과 별개로 서버가 거절한다 — 화면을 거치지 않고 API 를 직접 불러도 바뀌지 않는다.
 * 로그인 없이 열어 두는 곳이라, 받는 요청 수도 주소마다 제한한다.
 */
class BlockWritesInReadOnlyDemo
{
    public const MESSAGE = '읽기 전용 데모에서는 바꿀 수 없습니다. 보기와 테스트 대화만 됩니다.';

    public const TOO_MANY = '잠시 요청이 너무 많아요. 조금 뒤에 다시 시도해 주세요.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('demo.read_only')) {
            return $next($request);
        }
        if (! $request->isMethodSafe() && ! $this->isPreview($request)) {
            return response()->json(['message' => self::MESSAGE], 403);
        }
        $limit = (int) config('demo.rate_limit_per_minute');
        if ($limit > 0) {
            $key = 'demo:'.$this->visitor($request);
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return response()->json(['message' => self::TOO_MANY], 429)->header('Retry-After', (string) RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, 60);
        }

        return $next($request);
    }

    /**
     * 요청한 사람의 주소. 화면(Next)과 nginx 를 거쳐 오므로 접속 주소는 늘 같은 컨테이너다 —
     * 앞단(Cloudflare)이 X-Forwarded-For 의 맨 뒤에 붙여 준 주소를 쓰고, 없으면 접속 주소를 쓴다.
     */
    private function visitor(Request $request): string
    {
        $forwarded = array_filter(array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For', ''))));

        return $forwarded === [] ? (string) $request->ip() : (string) end($forwarded);
    }

    /** 미리보기는 저장하지 않고 대화 실행 서비스의 엔진으로 돌려 보기만 한다 — 읽기 전용에서도 된다. */
    private function isPreview(Request $request): bool
    {
        return $request->isMethod('POST') && $request->is('api/v1/bots/*/preview/*');
    }
}
