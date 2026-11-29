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
                'graph' => $flowData->graph,
                'live_version' => $flowData->live->ver ?? null,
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
                'published_at' => $this->time($history->at),
            ]);
        }
    }

    /**
     * 이미 있는 예시 봇에 처음 데이터의 새 시나리오 · 인텐트만 더한다(demo:catch-up) — 「처음 데이터로 되돌리기」는 예시 봇을 지우고 다시 만들므로,
     * 예시 봇에 고친 것을 남긴 채 처음 데이터에 새로 생긴 것만 따라잡을 때 쓴다.
     * 있는 시나리오(같은 flow_key) · 인텐트(같은 이름)는 고치지 않고, DB 에 없는 예시 봇은 만들지 않는다.
     *
     * @return array<string, array{intents: list<string>, flows: list<string>}> 봇마다 더한 것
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
            $keys = $bot->flows()->pluck('flow_key')->all();
            $position = (int) $bot->flows()->max('position');
            $newFlows = [];
            foreach ($data->flows as $flowData) {
                if (in_array($flowData->id, $keys, true)) {
                    continue;
                }
                $flow = new Flow([
                    'bot_id' => $bot->id, 'flow_key' => $flowData->id, 'name' => $flowData->name, 'kind' => $flowData->kind, 'active' => (bool) $flowData->active,
                    'graph' => $flowData->graph, 'live_version' => $flowData->live->ver ?? null, 'live_graph' => $flowData->live->graph ?? null,
                    'live_at' => isset($flowData->live) ? $this->time($flowData->live->at) : null, 'position' => ++$position,
                ]);
                $flow->save();
                $newFlows[] = $flowData->name;
            }
            foreach (array_reverse($data->history ?? []) as $history) {
                if (in_array($history->flow, $newFlows, true)) {
                    FlowPublish::create([
                        'bot_id' => $bot->id, 'flow_key' => collect($data->flows)->firstWhere('name', $history->flow)?->id ?? '',
                        'flow_name' => $history->flow, 'version' => $history->ver, 'memo' => $history->memo ?? '', 'published_at' => $this->time($history->at),
                    ]);
                }
            }
            if ($newIntents !== [] || $newFlows !== []) {
                $added[$bot->id] = ['intents' => array_column($newIntents, 'name'), 'flows' => $newFlows];
            }
        }

        return $added;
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
}
