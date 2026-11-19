<?php

namespace Tests\Unit\Support;

use App\Support\GraphValidator;
use PHPUnit\Framework\TestCase;

/**
 * 그래프 검사의 세부 규칙 — HTTP 없이 본다. 저장 · 공개가 이 결과로 막히는 것은 feature test(FlowApiTest · PublishCheckApiTest)가 본다.
 */
class GraphValidatorTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array<string, mixed>>  $edges
     */
    private function graph(array $nodes, array $edges = []): object
    {
        return json_decode(json_encode(['nodes' => $nodes, 'edges' => $edges]));
    }

    /** @return array<string, mixed> */
    private function node(string $id, string $type, array $cfg = []): array
    {
        return ['id' => $id, 'type' => $type, 'title' => $id, 'cfg' => (object) $cfg];
    }

    /**
     * @return array{key: string, name: string, kind: string, active: bool, live: ?object}
     */
    private function flow(string $key, string $kind, bool $active, ?object $live): array
    {
        return ['key' => $key, 'name' => $key.' 이름', 'kind' => $kind, 'active' => $active, 'live' => $live];
    }

    public function test_well_formed_graph_has_no_structure_errors(): void
    {
        $graph = $this->graph(
            [$this->node('s', 'start'), $this->node('m', 'message')],
            [['from' => 's', 'port' => '다음', 'to' => 'm']],
        );

        $this->assertSame([], GraphValidator::structureErrors($graph));
    }

    public function test_graph_without_node_and_edge_lists_is_rejected_with_one_reason(): void
    {
        $this->assertSame(['그래프에는 nodes·edges 배열이 있어야 합니다.'], GraphValidator::structureErrors(null));
        $this->assertSame(['그래프에는 nodes·edges 배열이 있어야 합니다.'], GraphValidator::structureErrors(json_decode('{"nodes": []}')));
    }

    public function test_each_broken_part_of_the_graph_gets_its_own_reason(): void
    {
        $graph = $this->graph(
            [$this->node('s', 'start'), $this->node('a', 'message'), $this->node('a', 'shout'), ['type' => 'end']],
            [
                ['from' => 's', 'port' => '다음', 'to' => 'a'],
                ['from' => 's', 'port' => '다음', 'to' => 'a'],
                ['from' => 'a', 'port' => '다음', 'to' => 'nowhere'],
                ['from' => 'a'],
            ],
        );

        $this->assertSame([
            '알 수 없는 노드 종류: shout',
            '노드 id 가 겹칩니다: a',
            '4번째 노드에 id·type 이 없습니다.',
            '한 출구에 연결이 두 개입니다: 다음',
            '없는 노드를 잇는 연결이 있습니다: a → nowhere',
            '연결에 from·port·to 가 없습니다.',
        ], GraphValidator::structureErrors($graph));
    }

    public function test_graph_must_have_exactly_one_start_node(): void
    {
        $none = $this->graph([$this->node('m', 'message')]);
        $two = $this->graph([$this->node('s1', 'start'), $this->node('s2', 'start')]);

        $this->assertSame(['시작 노드는 정확히 하나여야 합니다.'], GraphValidator::structureErrors($none));
        $this->assertSame(['시작 노드는 정확히 하나여야 합니다.'], GraphValidator::structureErrors($two));
    }

    public function test_start_intent_is_read_from_the_start_node_or_is_empty(): void
    {
        $this->assertSame('예약 변경', GraphValidator::startIntent($this->graph([$this->node('s', 'start', ['intent' => '예약 변경'])])));
        $this->assertSame('', GraphValidator::startIntent($this->graph([$this->node('s', 'start')])));
        $this->assertSame('', GraphValidator::startIntent(null));
    }

    public function test_module_calls_lists_each_called_module_once(): void
    {
        $graph = $this->graph([
            $this->node('s', 'start'),
            $this->node('a', 'module', ['module' => 'm_verify']),
            $this->node('b', 'module', ['module' => 'm_verify']),
            $this->node('c', 'module', ['module' => 'm_pay']),
            $this->node('d', 'module'),
        ]);

        $this->assertSame(['m_verify', 'm_pay'], GraphValidator::moduleCalls($graph));
        $this->assertSame([], GraphValidator::moduleCalls(null));
    }

    public function test_live_scenario_with_same_intent_is_found_only_when_it_is_published_on_and_not_itself(): void
    {
        $startsWithChange = $this->graph([$this->node('s', 'start', ['intent' => '예약 변경'])]);
        $flows = [
            $this->flow('self', '일반', true, $startsWithChange),
            $this->flow('off', '일반', false, $startsWithChange),
            $this->flow('draft', '일반', true, null),
            $this->flow('module', '모듈', true, $startsWithChange),
        ];

        $this->assertNull(GraphValidator::liveScenarioStartingWith('예약 변경', 'self', $flows));

        $flows[] = $this->flow('live', '일반', true, $startsWithChange);

        $this->assertSame('live 이름', GraphValidator::liveScenarioStartingWith('예약 변경', 'self', $flows));
        $this->assertNull(GraphValidator::liveScenarioStartingWith('환불', 'self', $flows));
    }

    public function test_publish_check_stops_at_structure_errors(): void
    {
        $broken = $this->graph([$this->node('m', 'message')]);

        $this->assertSame(['시작 노드는 정확히 하나여야 합니다.'], GraphValidator::publishErrors($broken, 'f1', '일반', [], []));
    }

    public function test_publish_check_reports_every_unknown_tool_and_missing_required_input(): void
    {
        $graph = $this->graph([
            $this->node('s', 'start', ['intent' => '예약 변경']),
            $this->node('t1', 'tool', ['part' => 'nope']),
            $this->node('t2', 'tool', ['part' => 'reservation_change', 'inputs' => ['예약번호' => 'reservation_no', '바꿀 이용일시' => ' ']]),
        ]);

        $errors = GraphValidator::publishErrors($graph, 'f1', '일반', [$this->flow('f1', '일반', true, null)], ['예약 변경']);

        $this->assertSame([
            '「t1」: API 도구가 없습니다',
            '「t2」: 필수 입력 「바꿀 이용일시」에 넣을 변수가 연결되지 않았습니다',
        ], $errors);
    }

    public function test_publish_check_finds_a_module_that_comes_back_to_itself_through_another_module(): void
    {
        $callsB = $this->graph([$this->node('s', 'start'), $this->node('call', 'module', ['module' => 'm_b']), $this->node('e', 'end')]);
        $callsC = $this->graph([$this->node('s', 'start'), $this->node('call', 'module', ['module' => 'm_c']), $this->node('e', 'end')]);
        $callsA = $this->graph([$this->node('s', 'start'), $this->node('call', 'module', ['module' => 'm_a']), $this->node('e', 'end')]);
        $flows = [
            $this->flow('m_a', '모듈', true, null),
            $this->flow('m_b', '모듈', true, $callsC),
            $this->flow('m_c', '모듈', true, $callsA),
        ];

        $errors = GraphValidator::publishErrors($callsB, 'm_a', '모듈', $flows, []);

        $this->assertSame(['「call」: 모듈이 돌고 돌아 자기 자신을 부릅니다'], $errors);
    }
}
