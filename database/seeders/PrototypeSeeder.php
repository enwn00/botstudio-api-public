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
        $bots = json_decode(file_get_contents(__DIR__.'/data/prototype-seed.json'));

        foreach ($bots as $data) {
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
