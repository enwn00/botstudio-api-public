<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 변수 화면의 쓰지 않는 변수 지우기 — 흐름(초안 · 공개본) · 인텐트 · API 도구 어디서도 안 쓰는 등록 변수만 지운다 */
class ContextApiTest extends TestCase
{
    use RefreshDatabase;

    private function botWithVars(): Bot
    {
        $bot = Bot::factory()->create([
            'contexts' => [
                ['name' => 'member_name', 'desc' => '이름', 'group' => '회원'],
                ['name' => 'qa_member_name', 'desc' => '옛 이름', 'group' => '새로 등록'],
                ['name' => 'old_code', 'desc' => '공개본만', 'group' => '새로 등록'],
                ['name' => 'slot_city', 'desc' => '슬롯', 'group' => '새로 등록'],
                ['name' => 'tool_out', 'desc' => '도구 출력', 'group' => '새로 등록'],
            ],
            'intents' => [['name' => '예약 변경', 'desc' => '', 'examples' => [], 'slots' => [['entity' => 'city', 'var' => 'slot_city']], 'answer' => '']],
            'settings' => ['tools' => [['id' => 'shop_find', 'name' => '찾기', 'outputs' => [['key' => 'tool_out', 'label' => '결과', 'type' => 'text', 'path' => 'x']]]]],
        ]);
        $graph = ['nodes' => [['id' => 'n1', 'type' => 'message', 'title' => '인사', 'cfg' => ['text' => '{member_name}님, 이름 member_name_masked 는 다른 낱말']]], 'edges' => []];
        $live = ['nodes' => [['id' => 'n1', 'type' => 'condition', 'title' => '옛 조건', 'cfg' => ['target' => 'old_code']]], 'edges' => []];
        Flow::factory()->create(['bot_id' => $bot->id, 'name' => '회의실 예약', 'graph' => $graph, 'live_graph' => $live, 'live_version' => 1]);

        return $bot;
    }

    public function test_usage_lists_every_registered_var_with_where_it_is_used(): void
    {
        $bot = $this->botWithVars();

        $this->getJson("/api/v1/bots/{$bot->id}/contexts/usage")->assertOk()->assertExactJson(['data' => [
            ['name' => 'member_name', 'used' => true, 'where' => ['흐름 회의실 예약']],
            ['name' => 'qa_member_name', 'used' => false, 'where' => []],
            ['name' => 'old_code', 'used' => true, 'where' => ['흐름 회의실 예약(공개본)']],
            ['name' => 'slot_city', 'used' => true, 'where' => ['인텐트 예약 변경']],
            ['name' => 'tool_out', 'used' => true, 'where' => ['API 도구 shop_find']],
        ]]);
    }

    public function test_unused_var_is_removed_and_no_release_is_made(): void
    {
        $bot = $this->botWithVars();

        $response = $this->deleteJson("/api/v1/bots/{$bot->id}/contexts/qa_member_name");

        $response->assertOk();
        $this->assertSame(['member_name', 'old_code', 'slot_city', 'tool_out'], array_column($response->json('data.contexts'), 'name'));
        $this->assertSame(['member_name', 'old_code', 'slot_city', 'tool_out'], array_column($bot->fresh()->contexts, 'name'));
        $this->assertSame(0, BotRelease::query()->count());
    }

    public function test_used_var_is_refused_with_409_and_where(): void
    {
        $bot = $this->botWithVars();

        foreach (['member_name' => '흐름 회의실 예약', 'old_code' => '흐름 회의실 예약(공개본)', 'slot_city' => '인텐트 예약 변경', 'tool_out' => 'API 도구 shop_find'] as $name => $where) {
            $this->deleteJson("/api/v1/bots/{$bot->id}/contexts/{$name}")
                ->assertStatus(409)
                ->assertJsonPath('message', "「{$name}」는 쓰는 곳이 있어 지울 수 없습니다: {$where}")
                ->assertJsonPath('where', [$where]);
        }
        $this->assertCount(5, $bot->fresh()->contexts);
    }

    public function test_name_not_in_the_list_is_404(): void
    {
        $bot = $this->botWithVars();

        $this->deleteJson("/api/v1/bots/{$bot->id}/contexts/nobody")->assertNotFound()->assertJsonPath('message', '변수 「nobody」가 목록에 없습니다.');
        $this->deleteJson("/api/v1/bots/{$bot->id}/contexts/Bad-Name")->assertNotFound();
        $this->assertCount(5, $bot->fresh()->contexts);
    }
}
