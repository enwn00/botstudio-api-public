<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use Database\Factories\FlowFactory;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 공개 검사 — 공개는 되는데 고객 대화에서 깨지는 것을 서버가 막는지 본다.
 */
class PublishCheckApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_accepts_jump_to_a_published_scenario_that_is_on(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published(1, FlowFactory::startOnlyGraph('환불 요청'))->create(['flow_key' => 'f_refund', 'name' => '환불 요청']);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::jumpingGraph('f_refund')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertOk()->assertJsonPath('data.flow.live.ver', 1);
    }

    public function test_publish_returns_422_when_jump_target_is_not_published(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->create(['flow_key' => 'f_refund', 'name' => '환불 요청', 'graph' => FlowFactory::startOnlyGraph('환불 요청')]);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::jumpingGraph('f_refund')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「환불로」: 넘어갈 시나리오 「환불 요청」 공개 전입니다. 그 시나리오를 먼저 공개하세요']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_jump_target_is_turned_off(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published(1, FlowFactory::startOnlyGraph('환불 요청'))->create(['flow_key' => 'f_refund', 'name' => '환불 요청', 'active' => false]);
        $scenario = Flow::factory()->for($bot)->create(['graph' => FlowFactory::jumpingGraph('f_refund')]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「환불로」: 넘어갈 시나리오 「환불 요청」 사용이 꺼져 있습니다. 켜거나 다른 시나리오로 바꾸세요']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_returns_422_when_required_tool_input_is_not_connected(): void
    {
        $scenario = Flow::factory()->create(['graph' => FlowFactory::toolGraph('reservation_list', [])]);

        $response = $this->postJson("/api/v1/bots/{$scenario->bot_id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「예약 내역 조회」: 필수 입력 「회원번호」에 넣을 변수가 연결되지 않았습니다']);
        $this->assertNull($scenario->fresh()->live_version);
    }

    public function test_publish_accepts_tool_whose_required_inputs_are_connected(): void
    {
        $scenario = Flow::factory()->create(['graph' => FlowFactory::toolGraph('reservation_list', ['회원번호' => 'member_no'])]);

        $response = $this->postJson("/api/v1/bots/{$scenario->bot_id}/flows/{$scenario->flow_key}/publish", ['memo' => '공개']);

        $response->assertOk()->assertJsonPath('data.flow.live.ver', 1);
    }

    public function test_publish_returns_422_when_another_live_scenario_starts_with_the_same_intent(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published()->create(['name' => '예약 변경']);
        $copy = Flow::factory()->for($bot)->create(['name' => '예약 변경 복사본']);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$copy->flow_key}/publish", ['memo' => '공개']);

        $response->assertUnprocessable()->assertJsonFragment(['「시작」: 「예약 변경」 인텐트로 시작하는 시나리오가 이미 공개되어 있습니다(「예약 변경」). 한 인텐트에는 시나리오 하나만 공개할 수 있습니다']);
        $this->assertNull($copy->fresh()->live_version);
    }

    public function test_publish_accepts_the_same_intent_while_the_other_scenario_is_off(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published()->create(['name' => '예약 변경', 'active' => false]);
        $copy = Flow::factory()->for($bot)->create(['name' => '예약 변경 복사본']);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/flows/{$copy->flow_key}/publish", ['memo' => '공개']);

        $response->assertOk()->assertJsonPath('data.flow.live.ver', 1);
    }

    public function test_turning_on_returns_422_when_a_live_scenario_with_the_same_intent_is_on(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published()->create(['name' => '예약 변경']);
        $second = Flow::factory()->for($bot)->published()->create(['name' => '예약 변경 복사본', 'active' => false]);

        $response = $this->putJson("/api/v1/bots/{$bot->id}/flows/{$second->flow_key}", ['active' => true]);

        $response->assertUnprocessable()->assertJsonFragment(['「예약 변경」 인텐트로 시작하는 시나리오가 이미 공개되어 켜져 있습니다(「예약 변경」). 그 시나리오를 먼저 끄세요.']);
        $this->assertFalse($second->fresh()->active);
    }

    public function test_turning_off_is_always_allowed(): void
    {
        $bot = Bot::factory()->create();
        $target = Flow::factory()->for($bot)->published(1, FlowFactory::startOnlyGraph('환불 요청'))->create(['flow_key' => 'f_refund', 'name' => '환불 요청']);
        Flow::factory()->for($bot)->published()->create(['graph' => FlowFactory::jumpingGraph('f_refund')]);

        $response = $this->putJson("/api/v1/bots/{$bot->id}/flows/f_refund", ['active' => false]);

        $response->assertOk();
        $this->assertFalse($target->fresh()->active);
    }

    public function test_seeded_live_versions_pass_the_publish_checks(): void
    {
        $this->seed(PrototypeSeeder::class);

        foreach (Flow::query()->whereNotNull('live_version')->get() as $flow) {
            $response = $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['graph' => $flow->live_graph, 'memo' => '다시 공개']);

            $response->assertOk();
        }
    }
}
