<?php

namespace App\Support;

use App\Models\Bot;
use App\Models\Flow;

/**
 * 공개 스냅샷 — 대화 실행 서비스에 넘기는 「지금 고객에게 나가야 하는 봇 한 벌」.
 * 모양은 botstudio-docker/docs/설계_MSA_전환.md 의 계약 1 이다. 초안 그래프 · 학습 전 예시 · 평가 세트 · 공개 이력은 넣지 않는다.
 */
final class ReleaseSnapshot
{
    /**
     * 릴리스 번호와 상관없는 내용. 이것이 마지막 릴리스와 같으면 새 릴리스를 만들지 않는다.
     *
     * @return array{name: string, channels: list<string>, skin: array<string, mixed>, intro: array<string, mixed>, nlu: array{ok: float, ask: float}, intents: list<array<string, mixed>>, entities: list<array<string, mixed>>, flows: list<array<string, mixed>>}
     */
    public static function content(Bot $bot): array
    {
        $bot->loadMissing('flows');
        $settings = BotSettings::merged($bot->name, $bot->settings);
        $nlu = BotNlu::thresholds($bot->nlu);

        return [
            'name' => $bot->name,
            'channels' => array_values($bot->channels ?? []),
            'skin' => $settings['skin'],
            'intro' => $settings['intro'],
            'nlu' => ['ok' => $nlu['ok'], 'ask' => $nlu['ask']],
            'intents' => array_map(fn (array $intent): array => [
                'name' => $intent['name'],
                'examples' => array_column($intent['examples'], 'text'),
                'slots' => $intent['slots'],
                'answer' => $intent['answer'],
            ], BotNlu::forChat($bot->intents ?? [])),
            'entities' => BotNlu::normalizeEntities($bot->entities ?? []),
            'flows' => $bot->flows
                ->filter(fn (Flow $flow): bool => $flow->live_version !== null && ($flow->active || $flow->kind === Flow::MODULE))
                ->map(fn (Flow $flow): array => [
                    'id' => $flow->flow_key,
                    'name' => $flow->name,
                    'kind' => $flow->kind,
                    'ver' => $flow->live_version,
                    'graph' => $flow->live_graph,
                ])->values()->all(),
        ];
    }

    /** 내용이 같으면 같은 값이 나온다. */
    public static function hash(array $content): string
    {
        return hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public static function build(Bot $bot, int $number, string $reason, array $content): array
    {
        return ['botId' => $bot->id, 'release' => $number, 'createdAt' => now()->toIso8601String(), 'reason' => $reason, ...$content];
    }
}
