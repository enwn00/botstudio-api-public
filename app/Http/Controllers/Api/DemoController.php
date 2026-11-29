<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\ReleasePublisher;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * 처음 데이터로 되돌리기 — 로컬 개발 환경에서만. 예시 봇(처음 데이터의 봇)만 지우고 다시 넣는다.
 * 새로 만든 봇 · 다른 작업의 봇은 남긴다(예전에는 모든 봇을 지웠다). 운영 · 읽기 전용 데모에서는 막는다.
 */
class DemoController extends Controller
{
    /** 되돌리면 무엇이 바뀌는지 — 확인 창이 보여 준다(다시 넣을 예시 봇 · 그대로 남는 봇) */
    public function plan(): JsonResponse
    {
        abort_unless(app()->isLocal(), 403, '로컬에서만 쓸 수 있습니다.');
        $examples = (new PrototypeSeeder)->examples();
        $bots = Bot::query()->orderBy('created_at')->orderBy('id')->get(['id', 'name']);

        return response()->json(['data' => [
            // name 은 처음 데이터의 이름, now 는 지금 DB 의 이름(고쳤으면 다르다 · 지웠으면 null)
            'examples' => collect($examples)->map(fn (string $name, string $id): array => ['id' => $id, 'name' => $name, 'now' => $bots->firstWhere('id', $id)?->name])->values(),
            'kept' => $bots->reject(fn (Bot $b): bool => array_key_exists($b->id, $examples))->map(fn (Bot $b): array => ['id' => $b->id, 'name' => $b->name])->values(),
        ]]);
    }

    public function reset(ReleasePublisher $releases): JsonResponse
    {
        abort_unless(app()->isLocal(), 403, '로컬에서만 쓸 수 있습니다.');

        $ids = DB::transaction(fn (): array => (new PrototypeSeeder)->resetExamples());
        // 다시 넣은 예시 봇도 새 릴리스로 나간다(릴리스 번호는 이어진다). 남긴 봇의 릴리스는 건드리지 않는다
        Bot::query()->whereIn('id', $ids)->orderBy('id')->each(fn (Bot $bot) => $releases->sync($bot, 'demo_reset'));

        return response()->json(['data' => ['reset' => $ids, 'kept' => Bot::query()->whereNotIn('id', $ids)->count()]]);
    }
}
