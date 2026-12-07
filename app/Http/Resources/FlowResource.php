<?php

namespace App\Http\Resources;

use App\Models\Flow;
use App\Support\DisplayTime;
use App\Support\SaveRevision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 대화그래프 하나. id 는 봇 안의 flow_key 다(「다른 흐름으로」 노드가 이 값을 가리킨다).
 *
 * @mixin Flow
 */
class FlowResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, customerName: ?string, kind: string, active: bool, archived: bool, graph: object, live: ?array{ver: int, customerName: ?string, graph: object, at: string}, updated: string, rev: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->flow_key,
            'name' => $this->name,
            // 고객용 이름 — 흐름 전환 확인 질문에 고객에게 보이는 이름. 비면(null) 시나리오 이름을 쓴다
            'customerName' => $this->customer_name,
            'kind' => $this->kind,
            'active' => $this->active,
            // 보관한 흐름 — 목록에서 숨기고 늘 꺼 둔다(보관을 풀어도 꺼진 채로 돌아온다)
            'archived' => (bool) $this->archived,
            'graph' => $this->graph,
            'live' => $this->live_version === null ? null : [
                'ver' => $this->live_version,
                // 운영 중인 판의 고객용 이름 — 초안(customerName)과 견줘 「운영 중 / 초안」을 가른다
                'customerName' => $this->live_customer_name,
                'graph' => $this->live_graph,
                'at' => DisplayTime::short($this->live_at),
            ],
            'updated' => DisplayTime::short($this->updated_at),
            // 저장 충돌 막기의 판(SaveRevision) — 저장할 때 baseRev 로 돌려보낸다
            'rev' => self::revOf($this->resource),
        ];
    }

    public static function revOf(Flow $flow): string
    {
        // 고객용 이름이 없는 흐름은 예전 판 값 그대로(이 칸이 생겨도 열어 둔 편집기가 충돌로 막히지 않게)
        return $flow->customer_name === null ? SaveRevision::of($flow->name, $flow->graph) : SaveRevision::of($flow->name, $flow->graph, $flow->customer_name);
    }
}
