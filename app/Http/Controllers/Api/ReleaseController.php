<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\ReleasePublisher;
use Illuminate\Http\JsonResponse;

class ReleaseController extends Controller
{
    /** 이 봇의 릴리스가 대화 실행 서비스에 반영됐는지. */
    public function show(Bot $bot, ReleasePublisher $releases): JsonResponse
    {
        return response()->json(['data' => $releases->status($bot->id)]);
    }

    /** [다시 보내기] — 못 보낸 릴리스를 다시 보낸다. 나가는 내용이 릴리스와 달라져 있으면 새 릴리스도 만든다. */
    public function deliver(Bot $bot, ReleasePublisher $releases): JsonResponse
    {
        $releases->sync($bot, 'redelivered');

        return response()->json(['data' => $releases->status($bot->id)]);
    }
}
