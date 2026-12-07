<?php

namespace App\Support;

use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Models\KnowledgeDoc;

/**
 * 공개 스냅샷 — 대화 실행 서비스에 넘기는 「지금 고객에게 나가야 하는 봇 한 벌」.
 * 모양은 botstudio-docker/docs/설계_MSA_전환.md 의 계약 1 이다. 초안 그래프 · 학습 전 예시 · 평가 세트 · 공개 이력은 넣지 않는다.
 */
final class ReleaseSnapshot
{
    /**
     * 릴리스 번호와 상관없는 내용. 이것이 마지막 릴리스와 같으면 새 릴리스를 만들지 않는다.
     *
     * @return array{name: string, channels: list<string>, skin: array<string, mixed>, intro: array<string, mixed>, nlu: array{ok: float, ask: float}, intents: list<array<string, mixed>>, entities: list<array<string, mixed>>, flows: list<array<string, mixed>>, knowledge: array{docs: list<array{id: string, title: string, ver: int}>, chunks: list<array{id: string, doc: string, heading: string, text: string, hash: string}>}}
     */
    public static function content(Bot $bot): array
    {
        $bot->loadMissing('flows');
        $settings = BotSettings::merged($bot->name, $bot->settings);
        $nlu = BotNlu::thresholds($bot->nlu);
        $publishedNames = self::publishedNames($bot);

        return [
            'name' => $bot->name,
            'channels' => array_values($bot->channels ?? []),
            'skin' => self::skinWithLogo($bot, $settings['skin']),
            'intro' => $settings['intro'],
            'tools' => $settings['tools'],
            // 상담사 연결 문구 — 넣었을 때만 싣는다(없는 봇은 예전 릴리스와 내용이 같아 새 릴리스가 생기지 않는다)
            ...($settings['handoff']['message'] === '' ? [] : ['handoff' => ['message' => $settings['handoff']['message']]]),
            'nlu' => ['ok' => $nlu['ok'], 'ask' => $nlu['ask']],
            'intents' => array_map(fn (array $intent): array => [
                'name' => $intent['name'],
                'examples' => array_column($intent['examples'], 'text'),
                'slots' => $intent['slots'],
                'answer' => $intent['answer'],
                ...(isset($intent['refuse']) ? ['refuse' => true] : []),
            ], BotNlu::forChat($bot->intents ?? [])),
            'entities' => BotNlu::normalizeEntities($bot->entities ?? []),
            'flows' => $bot->flows
                ->filter(fn (Flow $flow): bool => $flow->live_version !== null && ($flow->active || $flow->kind === Flow::MODULE))
                ->map(fn (Flow $flow): array => [
                    'id' => $flow->flow_key,
                    // 공개할 때의 이름 — 초안에서 이름만 바꿔도 고객에게는 공개해야 나간다.
                    // live_name 이 없는 흐름(그 칸을 넣기 전에 공개 · 처음 데이터 · 가져온 봇)은 그 판의 공개 이력 이름, 그것도 없으면 지금 이름
                    'name' => $flow->live_name ?? $publishedNames["{$flow->flow_key}#{$flow->live_version}"] ?? $flow->name,
                    // 고객용 이름(공개할 때의 값) — 있을 때만 싣는다. 없는 흐름은 예전 릴리스와 내용이 같아 새 릴리스가 생기지 않는다
                    ...($flow->live_customer_name === null ? [] : ['customerName' => $flow->live_customer_name]),
                    'kind' => $flow->kind,
                    'ver' => $flow->live_version,
                    'graph' => $flow->live_graph,
                ])->values()->all(),
            // 공개된 지식 문서의 공개본만, 조각으로 나눠 싣는다
            'knowledge' => self::knowledge($bot->knowledgeDocs()->published()->get()->map(fn (KnowledgeDoc $doc): array => [
                'id' => $doc->doc_key, 'title' => (string) $doc->live_title, 'body' => (string) $doc->live_body, 'ver' => (int) $doc->live_version,
            ])->all()),
        ];
    }

    /**
     * live_name 이 비어 있는 운영 흐름의 공개 이력 이름(「flow_key#판」 → 이름). 그런 흐름이 없으면 묻지 않는다.
     *
     * @return array<string, string>
     */
    private static function publishedNames(Bot $bot): array
    {
        $missing = $bot->flows->filter(fn (Flow $flow): bool => $flow->live_version !== null && $flow->live_name === null);
        if ($missing->isEmpty()) {
            return [];
        }

        return FlowPublish::query()->where('bot_id', $bot->id)->whereIn('flow_key', $missing->pluck('flow_key')->all())
            ->get(['flow_key', 'version', 'flow_name'])
            ->mapWithKeys(fn (FlowPublish $row): array => ["{$row->flow_key}#{$row->version}" => (string) $row->flow_name])->all();
    }

    /**
     * 지식 문서들을 릴리스에 실을 모양으로 — 문서 목록과, 문서마다 나눈 조각(본문 · 제목 경로 · hash).
     *
     * @param  list<array{id: string, title: string, body: string, ver: int}>  $docs
     * @return array{docs: list<array{id: string, title: string, ver: int}>, chunks: list<array{id: string, doc: string, heading: string, text: string, hash: string}>}
     */
    private static function knowledge(array $docs): array
    {
        return [
            'docs' => array_map(fn (array $doc): array => ['id' => $doc['id'], 'title' => $doc['title'], 'ver' => $doc['ver']], $docs),
            'chunks' => array_merge([], ...array_map(fn (array $doc): array => KnowledgeChunker::chunks($doc['id'], $doc['title'], $doc['body']), $docs)),
        ];
    }

    /**
     * 미리보기 스냅샷 — 관리자 테스트 탭이 공개 전 초안을 돌려 볼 때 쓴다. 릴리스 번호가 없고, 고객에게 나가지 않는다.
     * 흐름은 초안 그래프(관리자 화면이 보낸 것, 없으면 저장된 초안)이고, 꺼 둔 흐름도 켜짐 여부(active)와 함께 넣는다.
     * 지식 문서도 초안(공개 전 문서 포함)을 싣는다.
     * 인텐트 · 엔터티 · 추론 기준은 릴리스와 같다(학습된 예시만).
     * 단 AI 봇 만들기(draftIntents)는 학습하지 않은 예시까지 싣는다 — 에이전트는 학습(고객에게 내보내기)을 하지 않고 초안으로만 시험한다.
     *
     * @param  list<array{id: string, name: string, customerName?: ?string, kind: string, active: bool, graph: mixed}>|null  $draftFlows
     * @return array<string, mixed>
     */
    public static function preview(Bot $bot, ?array $draftFlows = null, bool $draftIntents = false): array
    {
        $content = self::content($bot);
        if ($draftIntents) {
            $content['intents'] = array_map(fn (array $intent): array => [
                'name' => $intent['name'],
                'examples' => array_column($intent['examples'], 'text'),
                'slots' => $intent['slots'],
                'answer' => $intent['answer'],
                ...(isset($intent['refuse']) ? ['refuse' => true] : []),
            ], BotNlu::fromStored($bot->intents ?? []));
        }
        $flows = $draftFlows ?? $bot->flows->map(fn (Flow $flow): array => [
            'id' => $flow->flow_key,
            'name' => $flow->name,
            ...($flow->customer_name === null ? [] : ['customerName' => $flow->customer_name]),
            'kind' => $flow->kind,
            'active' => $flow->active,
            'graph' => $flow->graph,
        ])->values()->all();
        // 화면이 보낸 초안에 고객용 이름이 없으면 저장된 값을 쓴다(편집기가 이 칸을 아직 보내지 않아도 테스트 탭이 같게 돈다)
        $saved = [];
        foreach ($bot->flows as $flow) {
            /** @var Flow $flow */
            if ($flow->customer_name !== null) {
                $saved[$flow->flow_key] = $flow->customer_name;
            }
        }
        $content['flows'] = array_map(fn (array $flow): array => [
            ...$flow,
            ...(! array_key_exists('customerName', $flow) && isset($saved[$flow['id']]) ? ['customerName' => $saved[$flow['id']]] : []),
            'ver' => 0,
        ], $flows);
        // 지식도 초안으로 — 공개 전 문서까지 테스트 탭에서 찾아볼 수 있게 한다
        $content['knowledge'] = self::knowledge($bot->knowledgeDocs()->get()->map(fn (KnowledgeDoc $doc): array => [
            'id' => $doc->doc_key, 'title' => $doc->title, 'body' => $doc->body, 'ver' => 0,
        ])->all());

        return ['botId' => $bot->id, 'createdAt' => now()->toIso8601String(), 'reason' => 'preview', ...$content];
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
        // botCreatedAt: 봇을 만든 때 — 챗봇 목록을 관리자 목록과 같은 순서(만든 때 → id)로 놓는 데 쓴다. 내용(content)에 넣지 않아 이 값 때문에 새 릴리스가 생기지 않는다
        return ['botId' => $bot->id, 'release' => $number, 'createdAt' => now()->toIso8601String(), 'botCreatedAt' => $bot->created_at?->toIso8601String(), 'reason' => $reason, ...$content];
    }

    /**
     * 스킨의 로고 — 그림(base64)까지 실어 대화 실행 서비스가 채팅 화면에 내준다. 그림이 없거나 해시가 다르면 로고를 뺀다
     *
     * @param  array<string, mixed>  $skin
     * @return array<string, mixed>
     */
    private static function skinWithLogo(Bot $bot, array $skin): array
    {
        $meta = BotLogoImage::metaOf(['skin' => $skin]);
        unset($skin['logo']);
        $logo = $meta === null ? null : $bot->logo;
        if ($meta !== null && $logo !== null && $logo->hash === $meta['hash']) {
            $skin['logo'] = [...$meta, 'data' => $logo->data];
        }

        return $skin;
    }
}
