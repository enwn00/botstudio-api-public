<?php

namespace App\Http\Middleware;

use App\Models\AiAgentToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 관리자 API 는 로그인해야 쓴다.
 * 읽기 전용 데모는 로그인 없이 연다 — 보기와 미리보기 대화만 되고, 바꾸는 요청은 BlockWritesInReadOnlyDemo 가 거절한다.
 * AI 봇 만들기 토큰을 실은 요청은 관리자 API(공개 · 삭제 · 다른 봇 포함)를 부를 수 없다 — 도구 경로(/ai-agent)만 쓴다.
 */
class RequireAdminLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has(AiAgentToken::HEADER)) {
            return response()->json(['message' => 'AI 봇 만들기 토큰으로는 관리자 API 를 부를 수 없습니다.'], 403);
        }
        if (config('demo.read_only') || Auth::check()) {
            return $next($request);
        }

        return response()->json(['message' => '로그인이 필요합니다.'], 401);
    }
}
