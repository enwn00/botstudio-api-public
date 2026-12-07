<?php

namespace App\Http\Middleware;

use App\Models\AiAgentToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI 봇 만들기 도구 경로의 쓰기 — 관리자가 계획을 확인하기 전에는 409(AIB-12).
 * 대화 실행 서비스도 대화 상태로 막지만, 서버는 프롬프트나 그쪽 상태에 기대지 않고 토큰의 확인 표시로 한 번 더 막는다.
 */
class RequireAiAgentConfirmed
{
    public const MESSAGE = '관리자가 계획을 확인하기 전에는 초안을 쓸 수 없습니다.';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('ai_agent');
        if (! $token instanceof AiAgentToken || $token->confirmed_at === null) {
            return response()->json(['message' => self::MESSAGE], 409);
        }

        return $next($request);
    }
}
