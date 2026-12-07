<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\EvalFailed;
use App\Support\EvalRunner;
use Illuminate\Http\JsonResponse;

/** 평가 세트 실행 — 저장된 평가 문장을 초안(저장된 흐름 · 학습된 예시)으로 돌려 정답률과 틀린 문장을 돌려준다 */
class EvalController extends Controller
{
    public function run(Bot $bot, EvalRunner $runner): JsonResponse
    {
        try {
            return response()->json(['data' => $runner->run($bot)]);
        } catch (EvalFailed $failed) {
            return response()->json(['message' => $failed->getMessage()], 503);
        }
    }
}
