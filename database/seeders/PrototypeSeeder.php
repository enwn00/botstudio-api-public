<?php

namespace Database\Seeders;

use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * 처음 데이터(가상의 공유오피스 고객센터 봇). data/prototype-seed.json 을 그대로 넣는다 — 인텐트 예시 · 엔터티 · 모듈 「본인 확인」 포함.
 * 봇이 하나라도 있으면 건너뛴다(컨테이너가 시작할 때마다 부르므로).
 */
class PrototypeSeeder extends Seeder
{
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
