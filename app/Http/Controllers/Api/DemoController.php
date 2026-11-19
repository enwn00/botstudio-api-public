<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\ReleasePublisher;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DemoController extends Controller
{
    /** 시안 처음 데이터로 되돌린다. 운영 환경에서는 막는다. */
    public function reset(ReleasePublisher $releases): JsonResponse
    {
        abort_unless(app()->isLocal(), 403, '로컬에서만 쓸 수 있습니다.');

        DB::transaction(function () {
            Bot::query()->delete();
            (new PrototypeSeeder)->run();
        });
        // 되돌린 내용도 새 릴리스로 나간다(릴리스 번호는 이어진다)
        Bot::query()->orderBy('id')->each(fn (Bot $bot) => $releases->sync($bot, 'demo_reset'));
        // 되돌리면서 없어진 봇(그동안 새로 만든 봇)은 실행 서비스에서도 내린다
        $releases->withdrawRemoved();

        return response()->json(['data' => ['reset' => true]]);
    }
}
