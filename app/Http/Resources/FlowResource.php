<?php

namespace App\Http\Resources;

use App\Models\Flow;
use App\Support\DisplayTime;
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
     * @return array{id: string, name: string, kind: string, active: bool, graph: object, live: ?array{ver: int, graph: object, at: string}, updated: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->flow_key,
            'name' => $this->name,
            'kind' => $this->kind,
            'active' => $this->active,
            'graph' => $this->graph,
            'live' => $this->live_version === null ? null : [
                'ver' => $this->live_version,
                'graph' => $this->live_graph,
                'at' => DisplayTime::short($this->live_at),
            ],
            'updated' => DisplayTime::short($this->updated_at),
        ];
    }
}
