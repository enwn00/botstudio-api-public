<?php

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Resources\ChatBotResource;
use App\Models\Bot;
use Illuminate\Http\JsonResponse;

/**
 * 챗봇 페이지(고객 화면) 전용 API. 읽기만 하고, 공개된 것만 준다.
 * 관리자용 API(/api/v1)와 주소를 나눠, 나중에 인증·호출 제한을 따로 걸 수 있게 한다.
 */
class BotController extends Controller
{
    /** 대화할 수 있는 봇 목록 — 공개된 흐름이 하나라도 있는 봇만 */
    public function index(): JsonResponse
    {
        $bots = Bot::query()
            ->whereHas('flows', fn ($flows) => $flows->where('active', true)->whereNotNull('live_version'))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'name', 'description', 'channels']);

        return response()->json(['data' => $bots->map(fn (Bot $bot): array => [
            'id' => $bot->id,
            'name' => $bot->name,
            'desc' => $bot->description,
            'channels' => $bot->channels ?? [],
        ])->all()]);
    }

    public function show(Bot $bot): ChatBotResource
    {
        return new ChatBotResource($bot);
    }
}
