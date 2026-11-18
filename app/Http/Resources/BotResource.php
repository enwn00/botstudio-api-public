<?php

namespace App\Http\Resources;

use App\Models\Bot;
use App\Support\BotSettings;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 봇 하나 — 시안(프론트) 과 같은 모양으로 흐름·공개 이력까지 담는다.
 *
 * @mixin Bot
 */
class BotResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, desc: string, channels: list<string>, created: ?string, intents: array, contexts: array, evals: array, settings: array{skin: array<string, mixed>, intro: array<string, mixed>}, flows: mixed, history: list<array{flow: string, ver: int, at: string, memo: string}>}
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['flows', 'publishes']);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'desc' => $this->description,
            'channels' => $this->channels ?? [],
            'created' => $this->created_on?->format('Y-m-d'),
            'intents' => $this->intents ?? [],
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
