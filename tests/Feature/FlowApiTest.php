<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlowApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_versions(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.php', PHP_VERSION);
    }

    public function test_health_says_whether_the_demo_data_can_be_reset_here(): void
    {
        // 테스트 환경은 로컬이 아니다 — 되돌리기는 로컬 개발 환경에서만 쓸 수 있다
        $this->getJson('/api/v1/health')->assertJsonPath('data.resettable', false);

        $this->app['env'] = 'local';
        $this->getJson('/api/v1/health')->assertJsonPath('data.resettable', true);

        config(['demo.read_only' => true]);
        $this->getJson('/api/v1/health')->assertJsonPath('data.resettable', false);
    }

    public function test_bot_list_returns_prototype_seed(): void
    {
        $this->seed(PrototypeSeeder::class);

        $response = $this->getJson('/api/v1/bots')->assertOk()->assertJsonCount(2, 'data');

        $change = collect($response->json('data.0.flows'))->firstWhere('id', 'f_change');
        $this->assertSame('예약 변경', $change['name']);
        $this->assertCount(13, $change['graph']['nodes']);
        $this->assertSame(4, $change['live']['ver']);
        $this->assertSame('12/07 10:30', $change['live']['at']);
        $this->assertFalse($change['archived']);
        $this->assertSame('입주 상담 신청', $response->json('data.0.history.0.flow'));
    }

    public function test_seeded_branch_tour_uses_the_list_and_web_nodes_and_can_be_published_again(): void
    {
        $this->seed(PrototypeSeeder::class);

        $tour = collect($this->getJson('/api/v1/bots')->json('data.0.flows'))->firstWhere('id', 'f_branches');
        $types = array_column($tour['live']['graph']['nodes'], 'type');
        $this->assertContains('list', $types);
        $this->assertContains('web', $types);

        // 처음 데이터의 목록 · 웹 콘텐츠 설정이 저장 규칙(ListRules · WebRules)을 통과한다 — 고치지 않고 다시 공개할 수 있다
        $this->postJson('/api/v1/bots/b1/flows/f_branches/publish', ['memo' => '다시 공개'])
            ->assertOk()->assertJsonPath('data.flow.live.ver', 2);
    }

    public function test_seeded_scenario_that_calls_the_module_can_be_published(): void
    {
        $this->seed(PrototypeSeeder::class);

        $response = $this->postJson('/api/v1/bots/b1/flows/f_booking/publish', ['memo' => '본인 확인 모듈 사용']);

        // 처음 데이터에서 이미 두 번 공개돼 있다(2판) — 다시 공개하면 3판이 된다
        $response->assertOk()->assertJsonPath('data.flow.live.ver', 3);
        $this->assertSame(3, Flow::where('flow_key', 'f_booking')->firstOrFail()->live_version);
    }

    public function test_seeded_flows_share_the_verify_module_and_the_handoff_flow_and_all_publish_again(): void
    {
        $this->seed(PrototypeSeeder::class);
        $flows = collect($this->getJson('/api/v1/bots')->json('data.0.flows'))->keyBy('id');
        $types = fn (string $key, string $type): array => array_values(array_filter($flows[$key]['graph']['nodes'], fn (array $n): bool => $n['type'] === $type));

        // 예약 변경도 회원 확인을 본인 확인 모듈로 부른다(폼 · 회원 찾기를 따로 두지 않는다)
        $this->assertSame('f_verify', $types('f_change', 'module')[0]['cfg']['module']);
        $this->assertNotContains('회원 확인', array_column($types('f_change', 'form'), 'title'));
        // 상담사 연결은 「상담사 연결」 흐름 한 곳 — 다른 흐름은 그리로 넘어간다
        foreach (['f_change', 'f_refund', 'f_booking'] as $key) {
            $this->assertSame([], $types($key, 'handoff'), $key);
            $this->assertSame(['f_handoff'], array_values(array_unique(array_map(fn (array $n): string => $n['cfg']['flow'], array_filter($types($key, 'jump'), fn (array $n): bool => $n['cfg']['flow'] === 'f_handoff')))), $key);
        }
        // 폼 안 목록 예시는 따로 둔 인텐트로 켜 두었다(4-FM, 원래 「예약 변경」과 함께 운영)
        $this->assertFalse($flows['f_change_list']['archived']);
        $this->assertTrue($flows['f_change_list']['active']);
        $this->assertSame(1, $flows['f_change_list']['live']['ver']);

        // 보관하지 않은 공개 흐름은 모두 고치지 않고 다시 공개할 수 있다(공개 검사 오류 0)
        foreach ($flows->reject(fn (array $f): bool => $f['archived'] || $f['live'] === null) as $key => $flow) {
            $this->postJson("/api/v1/bots/b1/flows/{$key}/publish", ['memo' => '다시 공개'])->assertOk();
        }
    }

    public function test_seeder_does_not_run_twice(): void
    {
        $this->seed(PrototypeSeeder::class);
        $this->seed(PrototypeSeeder::class);

        $this->assertSame(2, Bot::count());
    }

    public function test_saving_draft_keeps_empty_objects(): void
    {
        $flow = Flow::factory()->create();
        $graph = [
            'nodes' => [
                ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
                ['id' => 'n2', 'type' => 'tool', 'title' => '도구', 'cfg' => ['part' => '', 'inputs' => new \stdClass], 'x' => 260, 'y' => 0],
            ],
            'edges' => [['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2']],
        ];

        $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}", ['graph' => $graph])->assertOk();

        $content = $this->getJson('/api/v1/bots')->assertOk()->getContent();
        $this->assertStringContainsString('"inputs":{}', $content);
        $this->assertStringNotContainsString('"inputs":[]', $content);
    }

    public function test_saving_rejects_graph_without_single_start(): void
    {
        $flow = Flow::factory()->create();
        $start = ['type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0];

        $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}", [
            'graph' => ['nodes' => [['id' => 'a'] + $start, ['id' => 'b'] + $start], 'edges' => []],
        ])->assertUnprocessable()->assertJsonFragment(['시작 노드는 정확히 하나여야 합니다.']);
    }

    public function test_saving_refuses_a_list_whose_css_or_template_breaks_the_rules_but_keeps_old_style_lists(): void
    {
        $flow = Flow::factory()->create();
        $start = ['id' => 's', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0];
        $list = fn (array $cfg): array => ['id' => 'l', 'type' => 'list', 'title' => '고르기', 'cfg' => $cfg, 'x' => 0, 'y' => 0];
        $url = "/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}";
        $base = ['from' => 'var', 'source' => 'reservations', 'html' => '<div>{when}</div>', 'css' => '', 'pick' => 'next'];

        $this->putJson($url, ['graph' => ['nodes' => [$start, $list(['source' => 'reservations', 'title' => '옛 목록', 'columns' => ['when'], 'saveTo' => 'x'])], 'edges' => []]])->assertOk();
        $this->putJson($url, ['graph' => ['nodes' => [$start, $list($base)], 'edges' => []]])->assertOk();
        $this->putJson($url, ['graph' => ['nodes' => [$start, $list([...$base, 'css' => '@import url(https://e.test/a.css);'])], 'edges' => []]])
            ->assertUnprocessable()->assertJsonFragment(['「고르기」: CSS 에는 @media · @supports 밖의 @규칙을 쓸 수 없습니다']);
        $this->putJson($url, ['graph' => ['nodes' => [$start, $list([...$base, 'html' => '<img src="x" onerror="alert(1)">'])], 'edges' => []]])
            ->assertUnprocessable()->assertJsonFragment(['「고르기」: 항목 HTML 에 on… 이벤트 속성은 쓸 수 없습니다']);
    }

    public function test_saving_refuses_a_web_node_whose_address_lets_a_variable_pick_the_site(): void
    {
        $flow = Flow::factory()->create();
        $start = ['id' => 's', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0];
        $web = fn (array $cfg): array => ['id' => 'w', 'type' => 'web', 'title' => '지점 상세', 'cfg' => $cfg, 'x' => 0, 'y' => 0];
        $url = "/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}";

        $this->putJson($url, ['graph' => ['nodes' => [$start, $web(['from' => 'url', 'url' => 'https://example.test/b/{branch_id}', 'selector' => 'main'])], 'edges' => []]])->assertOk();
        $this->putJson($url, ['graph' => ['nodes' => [$start, $web(['from' => 'url', 'url' => 'https://{host}/b'])], 'edges' => []]])
            ->assertUnprocessable()->assertJsonFragment(['「지점 상세」: {변수}는 주소의 경로 · 질의에만 넣을 수 있습니다(호스트에는 못 넣음)']);
        $this->putJson($url, ['graph' => ['nodes' => [$start, $web(['from' => 'html', 'html' => '<p>안내</p>', 'selector' => 'a:hover'])], 'edges' => []]])
            ->assertUnprocessable();
    }

    public function test_saving_accepts_a_chart_node_and_refuses_one_past_the_limits(): void
    {
        $flow = Flow::factory()->create();
        $start = ['id' => 's', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0];
        $chart = fn (array $cfg): array => ['id' => 'c', 'type' => 'chart', 'title' => '주문 차트', 'cfg' => $cfg, 'x' => 0, 'y' => 0];
        $url = "/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}";
        $ok = ['source' => 'daily_orders', 'kind' => 'bar', 'x' => 'day', 'series' => [['field' => 'orders', 'label' => '주문 수', 'color' => 'green']], 'max' => 31];

        $this->putJson($url, ['graph' => ['nodes' => [$start, $chart($ok)], 'edges' => []]])->assertOk();
        $this->putJson($url, ['graph' => ['nodes' => [$start, $chart([...$ok, 'max' => 100])], 'edges' => []]])
            ->assertUnprocessable()->assertJsonFragment(['「주문 차트」: 그릴 점 수는 1~60입니다']);
    }

    public function test_seeded_move_in_form_uses_the_new_form_fields_and_can_be_published_again(): void
    {
        $this->seed(PrototypeSeeder::class);

        $flow = collect($this->getJson('/api/v1/bots')->json('data.0.flows'))->firstWhere('id', 'f_move_in');
        $types = array_column($flow['live']['graph']['nodes'][1]['cfg']['fields'], 'type');
        foreach (['radio', 'select', 'consent', 'address', 'date'] as $type) {
            $this->assertContains($type, $types);
        }
        // 처음 데이터의 입력 폼 설정이 저장 · 공개 규칙(FormRules)을 통과한다
        $this->postJson('/api/v1/bots/b1/flows/f_move_in/publish', ['memo' => '다시 공개'])
            ->assertOk()->assertJsonPath('data.flow.live.ver', 3);
    }

    public function test_publish_adds_version_and_history_without_touching_previous_draft(): void
    {
        $flow = Flow::factory()->create();
        $url = "/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish";

        $this->postJson($url, ['memo' => '첫 공개'])->assertOk()->assertJsonPath('data.flow.live.ver', 1);
        $this->postJson($url, ['memo' => '두 번째'])->assertOk()->assertJsonPath('data.flow.live.ver', 2);

        $this->getJson('/api/v1/bots')
            ->assertJsonPath('data.0.history.0.memo', '두 번째')
            ->assertJsonPath('data.0.history.1.memo', '첫 공개');
    }

    public function test_publish_rejects_tool_without_part(): void
    {
        $flow = Flow::factory()->create();
        $graph = [
            'nodes' => [
                ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
                ['id' => 'n2', 'type' => 'tool', 'title' => '결제 취소', 'cfg' => ['part' => '', 'inputs' => new \stdClass], 'x' => 260, 'y' => 0],
            ],
            'edges' => [],
        ];

        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['graph' => $graph])
            ->assertUnprocessable()
            ->assertJsonFragment(['「결제 취소」: API 도구가 없습니다']);
        $this->assertNull($flow->fresh()->live_version);
    }

    public function test_unknown_flow_returns_404_with_a_readable_message(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->deleteJson("/api/v1/bots/{$bot->id}/flows/nope");

        $response->assertNotFound()->assertExactJson(['message' => '요청한 것을 찾을 수 없습니다.']);
    }

    public function test_validation_message_says_how_many_more_errors_there_are_in_korean(): void
    {
        $flow = Flow::factory()->create();
        $graph = [
            'nodes' => [
                ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
                ['id' => 'n2', 'type' => 'tool', 'title' => '결제 취소', 'cfg' => ['part' => '', 'inputs' => new \stdClass], 'x' => 260, 'y' => 0],
                ['id' => 'n3', 'type' => 'tool', 'title' => '환불 접수', 'cfg' => ['part' => '', 'inputs' => new \stdClass], 'x' => 520, 'y' => 0],
            ],
            'edges' => [],
        ];

        $response = $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['graph' => $graph]);

        $response->assertUnprocessable()
            ->assertJsonPath('message', '「결제 취소」: API 도구가 없습니다 (외 1건)')
            ->assertJsonPath('errors.graph.1', '「환불 접수」: API 도구가 없습니다');
    }

    public function test_archiving_hides_a_scenario_turned_off_and_restoring_keeps_it_off(): void
    {
        $this->seed(PrototypeSeeder::class);
        $url = '/api/v1/bots/b1/flows/f_coupon';

        $this->putJson($url, ['archived' => true])->assertOk()->assertJsonPath('data.archived', true)->assertJsonPath('data.active', false);
        $this->putJson($url, ['active' => true])->assertUnprocessable()->assertJsonPath('errors.active.0', '보관한 시나리오는 켤 수 없습니다. 보관을 먼저 풀어 주세요.');

        $this->putJson($url, ['archived' => false])->assertOk()->assertJsonPath('data.archived', false)->assertJsonPath('data.active', false);
        $this->putJson($url, ['active' => true])->assertOk()->assertJsonPath('data.active', true);
    }

    public function test_basic_flows_and_modules_in_use_cannot_be_archived(): void
    {
        $this->seed(PrototypeSeeder::class);

        $this->putJson('/api/v1/bots/b1/flows/f_handoff', ['archived' => true])->assertUnprocessable()->assertJsonPath('errors.archived.0', '기본 흐름은 보관할 수 없습니다.');
        $this->putJson('/api/v1/bots/b1/flows/f_verify', ['archived' => true])->assertUnprocessable();
        $this->assertFalse(Flow::where('flow_key', 'f_verify')->firstOrFail()->archived);
    }

    public function test_system_flow_cannot_be_deleted(): void
    {
        $flow = Flow::factory()->system('폴백')->create();

        $this->deleteJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}")->assertUnprocessable();
        $this->assertModelExists($flow);
    }

    public function test_creating_flow_validates_key_and_keeps_bot_scope(): void
    {
        $bot = Bot::factory()->create();
        $payload = ['id' => 'f_new', 'name' => '새 흐름', 'kind' => '일반', 'active' => true, 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => ''], 'x' => 0, 'y' => 0]], 'edges' => []]];

        $this->postJson("/api/v1/bots/{$bot->id}/flows", ['id' => '한글키'] + $payload)->assertUnprocessable();
        $this->postJson("/api/v1/bots/{$bot->id}/flows", $payload)->assertCreated()->assertJsonPath('data.id', 'f_new');
        $this->postJson("/api/v1/bots/{$bot->id}/flows", $payload)->assertUnprocessable();
    }
}
