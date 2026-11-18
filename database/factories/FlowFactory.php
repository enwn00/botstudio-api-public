<?php

namespace Database\Factories;

use App\Models\Bot;
use App\Models\Flow;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Flow>
 */
class FlowFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bot_id' => Bot::factory(),
            'flow_key' => 'f'.Str::lower(Str::random(8)),
            'name' => '예약 변경',
            'kind' => '일반',
            'active' => true,
            'graph' => self::startOnlyGraph(),
            'position' => 0,
        ];
    }

    /** 시작 노드 하나만 있는 그래프. */
    public static function startOnlyGraph(string $intent = '예약 변경'): object
    {
        return (object) [
            'nodes' => [(object) ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => (object) ['intent' => $intent], 'x' => 40, 'y' => 60]],
            'edges' => [],
        ];
    }

    public function system(string $kind): static
    {
        return $this->state(fn (): array => ['kind' => $kind, 'name' => $kind]);
    }

    /** 공개까지 한 흐름. 운영 그래프를 따로 주지 않으면 초안과 같다. */
    public function published(int $version = 1, ?object $liveGraph = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'live_version' => $version,
            'live_graph' => $liveGraph ?? $attributes['graph'],
            'live_at' => now(),
        ]);
    }
}
