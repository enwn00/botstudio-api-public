<?php

namespace App\Http\Resources;

use App\Models\Bot;
use App\Models\Flow;
use App\Support\BotNlu;
use App\Support\BotSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 챗봇 페이지(고객 화면)가 받아 가는 봇.
 * 관리자용 BotResource 와 달리 **공개한 것만** 준다: 켜져 있고 공개된 흐름(모듈은 공개만 되어 있으면)의 운영 그래프, 스킨, 인트로, 학습된 예시 문장.
 * 초안 그래프·학습 전 예시·평가 세트·공개 이력·변수 목록 같은 관리 정보는 내보내지 않는다.
 *
 * @mixin Bot
 */
class ChatBotResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, channels: list<string>, skin: array<string, mixed>, intro: array<string, mixed>, intents: array, entities: array, nlu: array{ok: float, ask: float}, flows: list<array{id: string, name: string, kind: string, ver: int, graph: object}>}
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('flows');
        $settings = BotSettings::merged($this->name, $this->settings);
        $nlu = BotNlu::thresholds($this->nlu);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'channels' => $this->channels ?? [],
            'skin' => $settings['skin'],
            'intro' => $settings['intro'],
            'intents' => BotNlu::forChat($this->intents ?? []),
            'entities' => BotNlu::normalizeEntities($this->entities ?? []),
            'nlu' => ['ok' => $nlu['ok'], 'ask' => $nlu['ask']],
            'flows' => $this->flows
                ->filter(fn ($flow): bool => $flow->live_version !== null && ($flow->active || $flow->kind === Flow::MODULE))
                ->map(fn ($flow): array => [
                    'id' => $flow->flow_key,
                    'name' => $flow->name,
                    'kind' => $flow->kind,
                    'ver' => $flow->live_version,
                    'graph' => $flow->live_graph,
                ])->values()->all(),
        ];
    }
}
