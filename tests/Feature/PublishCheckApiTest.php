<?php

namespace Tests\Feature;

use App\Models\Flow;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 공개 검사 — 공개는 되는데 고객 대화에서 깨지는 것을 서버가 막는지 본다.
 */
class PublishCheckApiTest extends TestCase
{
    use RefreshDatabase;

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
}
