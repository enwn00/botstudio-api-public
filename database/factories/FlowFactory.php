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

    /** 시작 → 종료(결과 이름) 뿐인 모듈 그래프. 종료 노드가 없는 모듈이 필요하면 $result 에 null 을 준다. */
    public static function moduleGraph(?string $result = '확인됨', ?string $callsModule = null): object
    {
        $nodes = [(object) ['id' => 'm1', 'type' => 'start', 'title' => '시작', 'cfg' => (object) [], 'x' => 40, 'y' => 60]];
        if ($callsModule !== null) {
            $nodes[] = (object) ['id' => 'm2', 'type' => 'module', 'title' => '모듈 호출', 'cfg' => (object) ['module' => $callsModule], 'x' => 300, 'y' => 60];
        }
        if ($result !== null) {
            $nodes[] = (object) ['id' => 'm3', 'type' => 'end', 'title' => '끝', 'cfg' => (object) ['text' => '', 'result' => $result], 'x' => 560, 'y' => 60];
        }

        return (object) ['nodes' => $nodes, 'edges' => []];
    }

    /** 「모듈 호출」 노드 하나로 $moduleKey 를 부르는 시나리오 그래프. */
    public static function callingGraph(string $moduleKey, string $intent = '예약 변경'): object
    {
        return (object) [
            'nodes' => [
                (object) ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => (object) ['intent' => $intent], 'x' => 40, 'y' => 60],
                (object) ['id' => 'n2', 'type' => 'module', 'title' => '본인 확인 부르기', 'cfg' => (object) ['module' => $moduleKey], 'x' => 300, 'y' => 60],
            ],
            'edges' => [(object) ['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2']],
        ];
    }

    /** 「시나리오 이동」 노드 하나로 $targetKey 로 넘어가는 시나리오 그래프. */
    public static function jumpingGraph(string $targetKey, string $intent = '예약 변경'): object
    {
        return (object) [
            'nodes' => [
                (object) ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => (object) ['intent' => $intent], 'x' => 40, 'y' => 60],
                (object) ['id' => 'n2', 'type' => 'jump', 'title' => '환불로', 'cfg' => (object) ['flow' => $targetKey], 'x' => 300, 'y' => 60],
            ],
            'edges' => [(object) ['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2']],
        ];
    }

    /**
     * API 도구 노드 하나가 있는 시나리오 그래프.
     *
     * @param  array<string, string>  $inputs  입력 이름 → 넣을 변수
     */
    public static function toolGraph(string $part, array $inputs, string $intent = '예약 변경'): object
    {
        return (object) [
            'nodes' => [
                (object) ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => (object) ['intent' => $intent], 'x' => 40, 'y' => 60],
                (object) ['id' => 'n2', 'type' => 'tool', 'title' => '예약 내역 조회', 'cfg' => (object) ['part' => $part, 'inputs' => (object) $inputs], 'x' => 300, 'y' => 60],
            ],
            'edges' => [(object) ['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2']],
        ];
    }

    /** 다른 시나리오가 불러 쓰는 모듈. */
    public function module(): static
    {
        return $this->state(fn (): array => ['kind' => Flow::MODULE, 'name' => '본인 확인', 'graph' => self::moduleGraph()]);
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
