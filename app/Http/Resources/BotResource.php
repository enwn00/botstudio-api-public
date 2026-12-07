<?php

namespace App\Http\Resources;

use App\Models\Bot;
use App\Support\BotLogoImage;
use App\Support\BotNlu;
use App\Support\BotSettings;
use App\Support\DisplayTime;
use App\Support\SaveRevision;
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
            // 인텐트 · 엔터티 · 변수 저장 충돌 막기의 판 — 저장할 때 nluBaseRev · contextsBaseRev 로 돌려보낸다
            'nluRev' => self::nluRevOf($this->resource),
            'contextsRev' => self::contextsRevOf($this->resource),
            'evals' => $this->evals ?? [],
            'settings' => $this->settingsWithLogoUrl(),
            // 스킨 · 인트로 저장 충돌 막기의 판 — 설정을 저장할 때 settingsBaseRev 로 돌려보낸다
            'settingsRev' => self::settingsRevOf($this->resource),
            'flows' => FlowResource::collection($this->flows),
            'history' => $this->publishes->map(fn ($publish): array => [
                'flow' => $publish->flow_name,
                'ver' => $publish->version,
                'at' => DisplayTime::short($publish->published_at),
                'memo' => $publish->memo,
            ])->values()->all(),
        ];
    }

    /**
     * 설정 — 로고가 있으면 관리자 화면이 그림을 받을 주소(url)를 붙인다
     *
     * @return array{skin: array<string, mixed>, intro: array<string, mixed>, tools: list<array<string, mixed>>}
     */
    private function settingsWithLogoUrl(): array
    {
        $settings = BotSettings::merged($this->name, $this->settings);
        $settings['tools'] = BotSettings::toolsForAdmin($settings['tools']);
        $logo = BotLogoImage::metaOf($settings);
        if ($logo !== null) {
            $settings['skin']['logo'] = [...$logo, 'url' => BotLogoImage::adminUrl($this->resource, (string) $logo['hash'])];
        }

        return $settings;
    }

    /** 인텐트 · 엔터티(저장된 그대로 — 학습 표시 포함)의 판 */
    public static function nluRevOf(Bot $bot): string
    {
        return SaveRevision::of($bot->intents ?? [], $bot->entities ?? []);
    }

    /** 변수 목록의 판 */
    public static function contextsRevOf(Bot $bot): string
    {
        return SaveRevision::of($bot->contexts ?? []);
    }

    /** 스킨 · 인트로(도구 포함, 저장된 그대로)의 판 */
    public static function settingsRevOf(Bot $bot): string
    {
        return SaveRevision::of($bot->settings);
    }
}
