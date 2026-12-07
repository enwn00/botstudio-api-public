<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\FlowResource;
use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Support\BotNlu;
use App\Support\DisplayTime;
use App\Support\GraphValidator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * 시나리오의 공개 판 — 이전 판 목록, 판 하나의 그래프, 이전 판을 초안으로 되돌리기.
 * 운영 버전(live)은 건드리지 않는다. 되돌린 초안을 다시 [공개]해야 고객에게 나간다.
 */
class FlowVersionController extends Controller
{
    use ReadsJsonBody;

    /** 판 목록 — 새 판부터. graph 가 없는 판(이 기능 전에 공개한 판)은 견주거나 되돌리지 못한다 */
    public function index(Bot $bot, string $flowKey): JsonResponse
    {
        $flow = $this->findFlow($bot, $flowKey);
        $rows = $this->publishes($bot, $flow)->get(['version', 'memo', 'published_at', 'graph']);

        return response()->json(['data' => $rows->map(fn (FlowPublish $row): array => [
            'ver' => $row->version,
            'at' => DisplayTime::short($row->published_at),
            'memo' => $row->memo,
            'live' => $row->version === $flow->live_version,
            'hasGraph' => $row->graph !== null || $row->version === $flow->live_version,
        ])->values()->all()]);
    }

    /** 판 하나의 그래프와 고객용 이름(비었으면 null) */
    public function show(Bot $bot, string $flowKey, int $version): JsonResponse
    {
        $flow = $this->findFlow($bot, $flowKey);
        $graph = $this->graphOf($bot, $flow, $version);

        return response()->json(['data' => ['ver' => $version, 'customerName' => $this->customerNameOf($bot, $flow, $version), 'graph' => $graph]]);
    }

    /** 판의 고객용 이름 — 운영 중인 판은 운영 값이 곧 그 판이다(이 칸을 넣기 전에 공개했어도). 없으면 null */
    private function customerNameOf(Bot $bot, Flow $flow, int $version): ?string
    {
        $name = $version === $flow->live_version
            ? $flow->live_customer_name
            : $this->publishes($bot, $flow)->where('version', $version)->value('customer_name');

        return is_string($name) ? $name : null;
    }

    /**
     * 이전 판을 초안으로 — 지금 초안을 그 판의 그래프와 고객용 이름으로 바꾼다(저장과 같은 검사를 거친다). 공개는 따로 한다.
     * 고객용 이름이 남지 않은 판(칸을 넣기 전에 공개했거나 비어 있던 판)은 초안의 고객용 이름을 그대로 둔다 — 모르는 값으로 지우지 않는다
     */
    public function restore(Bot $bot, string $flowKey, int $version): FlowResource
    {
        $flow = $this->findFlow($bot, $flowKey);
        $graph = $this->graphOf($bot, $flow, $version);
        $errors = GraphValidator::saveErrors($graph, BotNlu::normalizeEntities($bot->getAttribute('entities') ?? []));
        if ($errors !== []) {
            $this->failWith('graph', ["v{$version}을 초안으로 되돌릴 수 없습니다. 그 뒤로 바뀐 것과 맞지 않습니다: ".implode(' / ', array_slice($errors, 0, 3))]);
        }
        $flow->setAttribute('graph', $graph);
        $customerName = $this->customerNameOf($bot, $flow, $version);
        if ($customerName !== null) {
            $flow->customer_name = $customerName;
        }
        $flow->save();

        return new FlowResource($flow);
    }

    private function graphOf(Bot $bot, Flow $flow, int $version): object
    {
        $row = $this->publishes($bot, $flow)->where('version', $version)->first();
        if ($row === null) {
            abort(404, "v{$version} 공개 이력이 없습니다.");
        }
        // 지금 운영 중인 판은 운영 그래프가 곧 그 판이다(이 기능 전에 공개해 이력에 그래프가 없어도)
        $graph = $row->graph ?? ($version === $flow->live_version ? $flow->live_graph : null);
        if ($graph === null) {
            $this->failWith('version', ["v{$version}은 판을 남기기 전에 공개해 내용이 없습니다. 견주거나 되돌릴 수 없습니다."]);
        }

        return (object) $graph;
    }

    /** @return Builder<FlowPublish> */
    private function publishes(Bot $bot, Flow $flow)
    {
        return FlowPublish::query()->where('bot_id', $bot->id)->where('flow_key', $flow->flow_key)->orderByDesc('version');
    }

    private function findFlow(Bot $bot, string $flowKey): Flow
    {
        return Flow::query()->where('bot_id', $bot->id)->where('flow_key', $flowKey)->firstOrFail();
    }
}
