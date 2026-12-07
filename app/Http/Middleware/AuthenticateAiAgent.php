<?php

namespace App\Http\Middleware;

use App\Models\AiAgentToken;
use App\Models\Bot;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI 봇 만들기의 도구 경로(/api/v1/ai-agent/...)는 실행 하나에만 쓰는 토큰으로만 들어온다(AIB-26).
 * 토큰이 없거나 지났으면 401, 토큰의 봇이 아닌 봇이면 403. 통과하면 토큰을 요청에 얹어 둔다(ai_agent).
 */
class AuthenticateAiAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = AiAgentToken::findUsable((string) $request->header(AiAgentToken::HEADER, ''));
        if ($token === null) {
            return response()->json(['message' => 'AI 봇 만들기 토큰이 없거나 시간이 지났습니다.'], 401);
        }
        $bot = $request->route('bot');
        $botId = $bot instanceof Bot ? $bot->id : (is_string($bot) ? $bot : null);
        if ($botId !== $token->bot_id) {
            return response()->json(['message' => '이 토큰으로는 다른 봇을 건드릴 수 없습니다.'], 403);
        }
        $request->attributes->set('ai_agent', $token);

        return $next($request);
    }
}
