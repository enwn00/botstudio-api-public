<?php

namespace App\Http\Resources;

use App\Models\Bot;
use App\Support\BotNlu;
use App\Support\BotSettings;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * 관리자 페이지가 받아 가는 봇 하나 — 흐름(초안 · 운영)과 공개 이력, 추론 데이터까지 담는다.
 *
 * @mixin Bot
 */
class BotResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, desc: string, channels: list<string>, created: ?string, intents: array, entities: array, nlu: array{ok: float, ask: float, trainedAt: string}, contexts: array, evals: array, settings: array{skin: array<string, mixed>, intro: array<string, mixed>}, flows: mixed, history: list<array{flow: string, ver: int, at: string, memo: string}>}
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['flows', 'publishes']);
        $nlu = BotNlu::thresholds($this->nlu);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'desc' => $this->description,
            'channels' => $this->channels ?? [],
            'created' => $this->created_on?->format('Y-m-d'),
            'intents' => BotNlu::fromStored($this->intents ?? []),
            'entities' => BotNlu::normalizeEntities($this->entities ?? []),
            'nlu' => ['ok' => $nlu['ok'], 'ask' => $nlu['ask'], 'trainedAt' => DisplayTime::short($nlu['trainedAt'] === null ? null : Carbon::parse($nlu['trainedAt']))],
            'contexts' => $this->contexts ?? [],
            'evals' => $this->evals ?? [],
            'settings' => BotSettings::merged($this->name, $this->settings),
            'flows' => FlowResource::collection($this->flows),
            'history' => $this->publishes->map(fn ($publish): array => [
                'flow' => $publish->flow_name,
                'ver' => $publish->version,
                'at' => DisplayTime::short($publish->published_at),
                'memo' => $publish->memo,
            ])->values()->all(),
        ];
    }
}
