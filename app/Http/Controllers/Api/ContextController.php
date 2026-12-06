<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\VariableUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** 등록 변수(변수 화면) — 쓰는 곳 보기와 쓰지 않는 변수 지우기 */
class ContextController extends Controller
{
    public function usage(Bot $bot): JsonResponse
    {
        return response()->json(['data' => VariableUsage::ofContexts($bot)]);
    }

    public function destroy(Bot $bot, string $name): JsonResponse
    {
        return DB::transaction(function () use ($bot, $name): JsonResponse {
            // 같은 봇을 동시에 고치는 요청(흐름 저장 · 변수 등록)과 겹치지 않게 봇 줄을 잠그고 다시 읽는다
            $bot = Bot::query()->whereKey($bot->id)->lockForUpdate()->firstOrFail();
            if (! preg_match(VariableUsage::NAME, $name) || ! in_array($name, VariableUsage::names($bot), true)) {
                return response()->json(['message' => "변수 「{$name}」가 목록에 없습니다."], 404);
            }
            $where = VariableUsage::where($bot, $name);
            if ($where !== []) {
                return response()->json(['message' => "「{$name}」는 쓰는 곳이 있어 지울 수 없습니다: ".implode(', ', $where), 'where' => $where], 409);
            }
            $left = array_values(array_filter(VariableUsage::rows($bot->getAttribute('contexts')), fn (array $c): bool => ($c['name'] ?? null) !== $name));
            $bot->setAttribute('contexts', $left);
            $bot->save();

            return response()->json(['data' => ['contexts' => $left]]);
        });
    }
}
