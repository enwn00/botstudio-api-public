<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use App\Support\ReleasePublisher;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModuleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_accepts_scenario_that_calls_a_published_module(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->module()->published()->create(['flow_key' => 'f_verify']);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::callingGraph('f_verify')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '모듈 사용']);

        $response->assertOk()->assertJsonPath('data.flow.live.ver', 1);
        $this->assertSame(1, $scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_called_module_is_not_published(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->module()->create(['flow_key' => 'f_verify']);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::callingGraph('f_verify')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「본인 확인 부르기」: 「본인 확인」 모듈이 아직 공개되지 않았습니다. 모듈을 먼저 공개하세요']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_module_call_points_at_a_scenario(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published()->create(['flow_key' => 'f_other']);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::callingGraph('f_other')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「본인 확인 부르기」: 부를 모듈을 고르세요']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_modules_call_each_other(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->module()->published(1, FlowFactory::moduleGraph('완료', 'f_b'))->create(['flow_key' => 'f_a', 'name' => '모듈 A']);
        $moduleB = Flow::factory()->for($bot)->module()->published()->create(['flow_key' => 'f_b', 'name' => '모듈 B']);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/f_b/publish", ['graph' => FlowFactory::moduleGraph('완료', 'f_a')]);

        $response->assertUnprocessable()->assertJsonFragment(['「모듈 호출」: 모듈이 돌고 돌아 자기 자신을 부릅니다']);
        $this->assertSame(1, $moduleB->fresh()->live_version);
    }

    public function test_publish_returns_422_when_module_has_no_end_node(): void
    {
        $module = Flow::factory()->module()->create(['graph' => FlowFactory::moduleGraph(null)]);

        $response = $this->postJson("/api/v1/bots/{$module->bot_id}/flows/{$module->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['모듈에는 종료 노드가 하나 이상 있어야 부른 곳으로 돌아갑니다']);
        $this->assertNull($module->fresh()->live_version);
    }

    public function test_publish_returns_422_when_jump_targets_a_module(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->module()->published()->create(['flow_key' => 'f_verify']);
        $scenario = Flow::factory()->for($bot)->create();
        $graph = [
            'nodes' => [
                ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
                ['id' => 'n2', 'type' => 'jump', 'title' => '넘어가기', 'cfg' => ['flow' => 'f_verify'], 'x' => 260, 'y' => 0],
            ],
            'edges' => [],
        ];

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['graph' => $graph]);

        $response->assertUnprocessable()->assertJsonFragment(['「넘어가기」: 넘어갈 시나리오가 올바르지 않습니다']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_start_intent_does_not_exist(): void
    {
        $scenario = Flow::factory()->create(['graph' => FlowFactory::startOnlyGraph('없는 인텐트')]);

        $response = $this->postJson("/api/v1/bots/{$scenario->bot_id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「시작」: 「없는 인텐트」 인텐트가 없습니다']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_delete_returns_422_while_a_scenario_calls_the_module(): void
    {
        $bot = Bot::factory()->create();
        $module = Flow::factory()->for($bot)->module()->create(['flow_key' => 'f_verify']);
        Flow::factory()->for($bot)->create(['name' => '회의실 예약', 'graph' => FlowFactory::callingGraph('f_verify')]);

        $response = $this->deleteJson("/api/v1/bots/{$bot->id}/flows/f_verify");

        $response->assertUnprocessable()->assertJsonFragment(['이 모듈을 부르는 시나리오가 있어 지울 수 없습니다: 회의실 예약']);
        $this->assertModelExists($module);
    }

    public function test_delete_removes_module_that_nothing_calls(): void
    {
        $module = Flow::factory()->module()->create();

        $response = $this->deleteJson("/api/v1/bots/{$module->bot_id}/flows/{$module->flow_key}");

        $response->assertOk()->assertJsonPath('data.deleted', $module->flow_key);
        $this->assertModelMissing($module);
    }

    public function test_release_carries_a_published_module_even_when_it_is_turned_off(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->module()->published(2)->create(['flow_key' => 'f_verify', 'active' => false]);
        Flow::factory()->for($bot)->module()->create(['flow_key' => 'f_draft_module']);

        $release = app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertCount(1, $release->snapshot->flows);
        $this->assertSame('f_verify', $release->snapshot->flows[0]->id);
        $this->assertSame('모듈', $release->snapshot->flows[0]->kind);
        $this->assertSame(2, $release->snapshot->flows[0]->ver);
    }
}
