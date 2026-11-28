<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 관리자 API 는 로그인해야 쓴다.
 * 읽기 전용 데모는 로그인 없이 연다 — 보기와 미리보기 대화만 되고, 바꾸는 요청은 BlockWritesInReadOnlyDemo 가 거절한다.
 */
class RequireAdminLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('demo.read_only') || Auth::check()) {
            return $next($request);
        }

        return response()->json(['message' => '로그인이 필요합니다.'], 401);
    }
}
