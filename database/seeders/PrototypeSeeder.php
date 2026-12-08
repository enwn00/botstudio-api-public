<?php

namespace Database\Seeders;

use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Models\KnowledgeDoc;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * 처음 데이터(가상의 공유오피스 고객센터 봇). data/prototype-seed.json 을 그대로 넣는다 — 인텐트 예시 · 엔터티 · 모듈 「본인 확인」 포함.
 * 지식 문서는 data/knowledge/*.md 를 공개된 상태로 넣는다(KNOWLEDGE 의 봇에).
 * 봇이 하나라도 있으면 건너뛴다(컨테이너가 시작할 때마다 부르므로).
 */
class PrototypeSeeder extends Seeder
{
    /** 봇 → [문서 키 → 문서 제목]. 본문은 data/knowledge/{문서 키}.md */
    private const KNOWLEDGE = ['b1' => ['refund_policy' => '환불 규정', 'usage_guide' => '이용 안내', 'price_table' => '요금표']];

    /** 처음에 끝 노드에 두었던 맺음말 — 대화가 끝나면 챗봇 화면이 같은 말을 붙이므로 처음 데이터에서 비웠다(2026-12-03) */
    private const OLD_END_TEXT = '더 궁금한 점이 있으면 편하게 물어보세요.';

    /**
     * 처음 데이터에서 고친 노드 — demo:catch-up 이 이미 있는 예시 봇에도 그 노드의 설정을 처음 데이터 것으로 바꾼다.
     * 관리자가 고친 노드를 덮어쓰지 않도록, 고치기 전의 처음 데이터 모양일 때만 바꾼다(old 가 그 판정).
     * 봇 → 시나리오 → 노드 → 판정('end_text': 맺음말이 옛 문구 · 'text:{옛 문구}': 안내 문구가 그 옛 문구 · 'no_field:{key}': 그 항목이 아직 없는 폼 ·
     * 'no_step_check:{n}': n번째(0부터) 단계에 아직 단계 검증이 없는 폼)
     */
    private const NODE_UPDATES = [
        'b1' => [
            'f_coupon' => ['nc2' => 'no_field:coupon_region', 'nc4' => 'end_text'],
            'f_branches' => ['nb6' => 'end_text', 'nb7' => 'text:'.self::OLD_BUTTON_AGAIN],
            'f_move_in' => ['nm4' => 'end_text', 'nm2' => 'no_step_check:1'],
            'f_fallback' => ['n4v' => 'text:'.self::OLD_NO_UNDERSTAND],
        ],
        'b2' => [
            'f5e' => ['n5h' => 'text:'.self::OLD_NO_UNDERSTAND],
        ],
    ];

    /** 1-3 에서 근거 없을 때의 말을 「죄송해요, 그 부분은 제가 정확히 안내해 드리기 어려워요. …」 한 모양으로 맞추기 전의 문구 */
    private const OLD_NO_UNDERSTAND = '잘 이해하지 못했어요. 「상담사」라고 하시면 연결해 드려요.';

    private const OLD_BUTTON_AGAIN = '그 부분은 제가 안내해 드리기 어려워요. 궁금한 점은 편하게 물어보시고, 아래에서 골라 주세요.';

    /**
     * 처음 데이터에서 이음선을 바꾼 시나리오 — demo:catch-up 이 이미 있는 예시 봇에도 처음 데이터 것으로 바꾼다.
     * 이음선이 아직 처음 데이터의 옛 도착 노드를 가리킬 때만 바꾸고(관리자가 고쳤으면 그대로), 처음 데이터에 새로 생긴 노드 · 이음선을 더한다.
     * 봇 → 시나리오 → 이음선 → 옛 도착 노드
     */
    private const EDGE_UPDATES = [
        // 1-2: 「지점 둘러보기」 버튼의 「그 외」가 끝으로 가 엉뚱한 말에 아무 답 없이 끝났다 → 안내 한 줄 뒤 버튼으로 돌아간다
        'b1' => ['f_branches' => ['eb7' => 'nb6']],
    ];

    public function run(): void
    {
        if (Bot::query()->exists()) {
            return;
        }
        foreach ($this->seedBots() as $data) {
            $this->createBot($data);
        }
    }

    /** 처음 데이터의 예시 봇 — id → 이름 */
    public function examples(): array
    {
        return collect($this->seedBots())->mapWithKeys(fn (object $b): array => [$b->id => $b->name])->all();
    }

    /**
     * 예시 봇만 처음 데이터로 다시 넣는다(「처음 데이터로 되돌리기」) — 예시 봇(처음 데이터의 id)은 지우고 새로 만들고,
     * 그 밖의 봇(새로 만든 봇 · 다른 작업의 봇)은 건드리지 않는다. 지운 예시 봇은 그 봇의 시나리오 · 문서 · 공개 이력까지 함께 지워진다.
     *
     * @return list<string> 다시 넣은 봇 id
     */
    public function resetExamples(): array
    {
        $bots = $this->seedBots();
        Bot::query()->whereIn('id', array_column($bots, 'id'))->delete();
        foreach ($bots as $data) {
            $this->createBot($data);
        }

        return array_column($bots, 'id');
    }

    /** @return list<object> */
    private function seedBots(): array
    {
        return json_decode(file_get_contents(__DIR__.'/data/prototype-seed.json'));
    }

    private function createBot(object $data): void
    {
        $bot = Bot::create([
            'id' => $data->id,
            'name' => $data->name,
            'description' => $data->desc ?? '',
            'channels' => $this->toArray($data->channels),
            'created_on' => $data->created ?? null,
            'intents' => $this->toArray($data->intents),
            'entities' => $this->toArray($data->entities ?? []),
            'nlu' => isset($data->nlu) ? $this->toArray($data->nlu) : null,
            'contexts' => $this->toArray($data->contexts),
            'evals' => $this->toArray($data->evals),
            'settings' => isset($data->settings) ? $this->toArray($data->settings) : null,
        ]);
        foreach ($data->flows as $position => $flowData) {
            $flow = new Flow([
                'bot_id' => $bot->id,
                'flow_key' => $flowData->id,
                'name' => $flowData->name,
                'kind' => $flowData->kind,
                'active' => (bool) $flowData->active,
                'archived' => (bool) ($flowData->archived ?? false),
                'graph' => $flowData->graph,
                'live_version' => $flowData->live->ver ?? null,
                // 공개할 때의 이름 — 비면 릴리스가 초안 이름을 써 이름만 바꿔도 새 릴리스가 생긴다
                'live_name' => isset($flowData->live) ? $flowData->name : null,
                'live_graph' => $flowData->live->graph ?? null,
                'live_at' => isset($flowData->live) ? $this->time($flowData->live->at) : null,
                'position' => $position,
            ]);
            $flow->timestamps = false;
            $flow->created_at = $this->time($flowData->updated);
            $flow->updated_at = $this->time($flowData->updated);
            $flow->save();
        }
        foreach (self::KNOWLEDGE[$bot->id] ?? [] as $docKey => $title) {
            $markdown = (string) file_get_contents(__DIR__."/data/knowledge/{$docKey}.md");
            KnowledgeDoc::create([
                'bot_id' => $bot->id, 'doc_key' => $docKey, 'title' => $title, 'body' => $markdown,
                'live_title' => $title, 'live_body' => $markdown, 'live_version' => 1, 'live_at' => now(),
                'position' => array_search($docKey, array_keys(self::KNOWLEDGE[$bot->id]), true),
            ]);
        }
        foreach (array_reverse($data->history ?? []) as $history) {
            $flowKey = collect($data->flows)->firstWhere('name', $history->flow)?->id ?? '';
            FlowPublish::create([
                'bot_id' => $bot->id,
                'flow_key' => $flowKey,
                'flow_name' => $history->flow,
                'version' => $history->ver,
                'memo' => $history->memo ?? '',
                'graph' => $this->publishedGraph($data, $history),
                'published_at' => $this->time($history->at),
            ]);
        }
    }

    /**
     * 이미 있는 예시 봇에 처음 데이터의 새 시나리오 · 인텐트만 더한다(demo:catch-up) — 「처음 데이터로 되돌리기」는 예시 봇을 지우고 다시 만들므로,
     * 예시 봇에 고친 것을 남긴 채 처음 데이터에 새로 생긴 것만 따라잡을 때 쓴다.
     * 있는 시나리오(같은 flow_key) · 인텐트(같은 이름)는 고치지 않고, DB 에 없는 예시 봇은 만들지 않는다.
     *
     * 있는 시나리오의 노드는 NODE_UPDATES 에 적은 것만, 처음 데이터의 옛 모양 그대로일 때 바꾼다(초안 · 운영 버전 둘 다).
     * 등록 변수(contexts)는 같은 이름이 없는 것만 더한다 — 새 시나리오가 만드는 변수가 「변수 목록에 아직 없습니다」로 남지 않게.
     *
     * @return array<string, array{intents: list<string>, flows: list<string>, nodes: list<string>, contexts: list<string>}> 봇마다 더하거나 바꾼 것
     */
    public function addMissing(): array
    {
        $added = [];
        foreach (json_decode(file_get_contents(__DIR__.'/data/prototype-seed.json')) as $data) {
            $bot = Bot::find($data->id);
            if (! $bot) {
                continue;
            }
            $names = array_column($bot->intents ?? [], 'name');
            $newIntents = array_values(array_filter($this->toArray($data->intents), fn (array $i): bool => ! in_array($i['name'], $names, true)));
            if ($newIntents !== []) {
                $bot->intents = [...($bot->intents ?? []), ...$newIntents];
                $bot->save();
            }
            $contextNames = array_column($bot->contexts ?? [], 'name');
            $newContexts = array_values(array_filter($this->toArray($data->contexts), fn (array $c): bool => ! in_array($c['name'], $contextNames, true)));
            if ($newContexts !== []) {
                $bot->contexts = [...($bot->contexts ?? []), ...$newContexts];
                $bot->save();
            }
            $keys = $bot->flows()->pluck('flow_key')->all();
            $position = (int) $bot->flows()->max('position');
            $newFlows = [];
            foreach ($data->flows as $flowData) {
                if (in_array($flowData->id, $keys, true)) {
                    continue;
                }
                $flow = new Flow([
                    'bot_id' => $bot->id, 'flow_key' => $flowData->id, 'name' => $flowData->name, 'kind' => $flowData->kind, 'active' => (bool) $flowData->active, 'archived' => (bool) ($flowData->archived ?? false),
                    'graph' => $flowData->graph, 'live_version' => $flowData->live->ver ?? null, 'live_name' => isset($flowData->live) ? $flowData->name : null, 'live_graph' => $flowData->live->graph ?? null,
                    'live_at' => isset($flowData->live) ? $this->time($flowData->live->at) : null, 'position' => ++$position,
                ]);
                $flow->save();
                $newFlows[] = $flowData->name;
            }
            foreach (array_reverse($data->history ?? []) as $history) {
                if (in_array($history->flow, $newFlows, true)) {
                    FlowPublish::create([
                        'bot_id' => $bot->id, 'flow_key' => collect($data->flows)->firstWhere('name', $history->flow)?->id ?? '',
                        'flow_name' => $history->flow, 'version' => $history->ver, 'memo' => $history->memo ?? '', 'graph' => $this->publishedGraph($data, $history), 'published_at' => $this->time($history->at),
                    ]);
                }
            }
            $changedNodes = [...$this->updateNodes($bot, $data, $newFlows), ...$this->updateEdges($bot, $data, $newFlows)];
            if ($newIntents !== [] || $newFlows !== [] || $changedNodes !== [] || $newContexts !== []) {
                $added[$bot->id] = ['intents' => array_column($newIntents, 'name'), 'flows' => $newFlows, 'nodes' => $changedNodes, 'contexts' => array_column($newContexts, 'name')];
            }
        }

        return $added;
    }

    /**
     * 있는 시나리오의 고친 노드(NODE_UPDATES)를 처음 데이터 것으로 바꾼다 — 노드가 처음 데이터의 옛 모양일 때만. 방금 더한 시나리오는 이미 새 것이라 건너뛴다.
     *
     * @param  list<string>  $newFlows  방금 더한 시나리오 이름
     * @return list<string> 바꾼 노드(「시나리오 › 노드」)
     */
    private function updateNodes(Bot $bot, object $data, array $newFlows): array
    {
        $changed = [];
        foreach (self::NODE_UPDATES[$bot->id] ?? [] as $flowKey => $nodes) {
            $seed = collect($data->flows)->firstWhere('id', $flowKey);
            $flow = Flow::where('bot_id', $bot->id)->where('flow_key', $flowKey)->first();
            if (! $seed || ! $flow || in_array($flow->name, $newFlows, true)) {
                continue;
            }
            $touched = false;
            foreach (['graph' => $seed->graph, 'live_graph' => $seed->live->graph ?? null] as $column => $seedGraph) {
                $graph = $flow->{$column};
                if (! is_object($graph) || ! is_object($seedGraph)) {
                    continue;
                }
                foreach ($nodes as $nodeId => $old) {
                    $node = collect($graph->nodes ?? [])->firstWhere('id', $nodeId);
                    $fresh = collect($seedGraph->nodes)->firstWhere('id', $nodeId);
                    if (! $node || ! $fresh || ! $this->isOld($node->cfg ?? null, $old)) {
                        continue;
                    }
                    $node->cfg = $fresh->cfg;
                    $changed[] = "{$flow->name} › ".($node->title ?? $nodeId);
                    $touched = true;
                }
                $flow->{$column} = $graph;
            }
            if ($touched) {
                $flow->save();
            }
        }

        return array_values(array_unique($changed));
    }

    /**
     * 있는 시나리오의 바뀐 이음선(EDGE_UPDATES)을 처음 데이터 것으로 바꾸고, 처음 데이터에만 있는 노드 · 이음선을 더한다 — 이음선이 옛 도착 노드를 가리킬 때만.
     *
     * @param  list<string>  $newFlows  방금 더한 시나리오 이름
     * @return list<string> 바꾼 이음선(「시나리오 › 출구 이름」)
     */
    private function updateEdges(Bot $bot, object $data, array $newFlows): array
    {
        $changed = [];
        foreach (self::EDGE_UPDATES[$bot->id] ?? [] as $flowKey => $edges) {
            $seed = collect($data->flows)->firstWhere('id', $flowKey);
            $flow = Flow::where('bot_id', $bot->id)->where('flow_key', $flowKey)->first();
            if (! $seed || ! $flow || in_array($flow->name, $newFlows, true)) {
                continue;
            }
            $touched = false;
            foreach (['graph' => $seed->graph, 'live_graph' => $seed->live->graph ?? null] as $column => $seedGraph) {
                $graph = $flow->{$column};
                if (! is_object($graph) || ! is_object($seedGraph)) {
                    continue;
                }
                $hit = false;
                foreach ($edges as $edgeId => $oldTo) {
                    $edge = collect($graph->edges ?? [])->firstWhere('id', $edgeId);
                    $fresh = collect($seedGraph->edges)->firstWhere('id', $edgeId);
                    if (! $edge || ! $fresh || ($edge->to ?? null) !== $oldTo) {
                        continue;
                    }
                    $edge->to = $fresh->to;
                    $changed[] = "{$flow->name} › ".($edge->port ?? $edgeId);
                    $hit = true;
                }
                if (! $hit) {
                    continue;
                }
                $nodeIds = collect($graph->nodes ?? [])->pluck('id')->all();
                $edgeIds = collect($graph->edges ?? [])->pluck('id')->all();
                $graph->nodes = [...($graph->nodes ?? []), ...array_values(array_filter($seedGraph->nodes, fn (object $n): bool => ! in_array($n->id, $nodeIds, true)))];
                $graph->edges = [...($graph->edges ?? []), ...array_values(array_filter($seedGraph->edges, fn (object $e): bool => ! in_array($e->id, $edgeIds, true)))];
                $flow->{$column} = $graph;
                $touched = true;
            }
            if ($touched) {
                $flow->save();
            }
        }

        return array_values(array_unique($changed));
    }

    /** 노드 설정이 고치기 전의 처음 데이터 모양인가 */
    private function isOld(mixed $cfg, string $old): bool
    {
        if (! is_object($cfg)) {
            return false;
        }
        if ($old === 'end_text') {
            return ($cfg->text ?? null) === self::OLD_END_TEXT;
        }
        if (str_starts_with($old, 'text:')) {
            return ($cfg->text ?? null) === substr($old, strlen('text:'));
        }
        if (str_starts_with($old, 'no_field:')) {
            $key = substr($old, strlen('no_field:'));

            return is_array($cfg->fields ?? null) && ! collect($cfg->fields)->contains(fn (mixed $f): bool => is_object($f) && ($f->key ?? null) === $key);
        }

        if (str_starts_with($old, 'no_step_check:')) {
            $step = ($cfg->steps ?? [])[(int) substr($old, strlen('no_step_check:'))] ?? null;

            return is_object($step) && ! isset($step->check);
        }

        return false;
    }

    /** 시안의 '11/10 18:20' 은 2026년으로 읽고, '방금' 같은 말은 지금으로 둔다. */
    private function time(?string $text): Carbon
    {
        if ($text !== null && preg_match('/^\d{2}\/\d{2} \d{2}:\d{2}$/', $text)) {
            return Carbon::createFromFormat('Y/m/d H:i', '2026/'.$text, config('app.timezone'));
        }

        return now();
    }

    private function toArray(mixed $value): array
    {
        return json_decode(json_encode($value ?? []), true) ?? [];
    }

    /** 처음 데이터의 공개 이력 한 줄의 그래프 — 지금 운영 중인 판이면 운영 그래프를 남기고, 그보다 옛 판은 그래프가 없다(비교 · 되돌리기를 못 함) */
    private function publishedGraph(object $data, object $history): ?object
    {
        $flow = collect($data->flows)->firstWhere('name', $history->flow);

        return $flow !== null && isset($flow->live) && ($flow->live->ver ?? null) === $history->ver ? $flow->live->graph : null;
    }
}
