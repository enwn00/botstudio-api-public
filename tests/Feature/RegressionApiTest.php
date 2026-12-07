<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\RegressionController;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 대화 단위 회귀 시험 — 저장 · 고치기 · 지우기와 모양 검사 */
class RegressionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);
    }

    /** @return array<string, mixed> */
    private function sample(string $name = '환불 묻기'): array
    {
        return [
            'name' => $name,
            'start' => ['vars' => ['member_no' => 'M-1'], 'caller' => '', 'customerId' => '', 'startCode' => ''],
            'steps' => [
                ['input' => null, 'expect' => ['say' => ['안녕하세요'], 'nodes' => ['s1', 'm1']]],
                ['input' => ['type' => 'text', 'text' => '환불하고 싶어요'], 'expect' => ['say' => ['환불 안내예요'], 'nodes' => ['r1']]],
            ],
        ];
    }

    public function test_a_saved_test_is_listed_updated_and_deleted(): void
    {
        $id = $this->postJson('/api/v1/bots/b1/regressions', $this->sample())->assertCreated()->json('data.id');

        $this->getJson('/api/v1/bots/b1/regressions')->assertOk()
            ->assertJsonPath('data.0.name', '환불 묻기')
            ->assertJsonPath('data.0.steps.1.input.text', '환불하고 싶어요')
            ->assertJsonPath('data.0.start.vars.member_no', 'M-1');
        // 다른 봇에서는 보이지 않는다
        $this->getJson('/api/v1/bots/b2/regressions')->assertOk()->assertJsonCount(0, 'data');

        // 기대값을 지금 결과로 바꾼다
        $next = $this->sample();
        $next['steps'][1]['expect']['say'] = ['바뀐 안내'];
        $this->putJson("/api/v1/bots/b1/regressions/{$id}", ['start' => $next['start'], 'steps' => $next['steps']])->assertOk()->assertJsonPath('data.steps.1.expect.say.0', '바뀐 안내');
        $this->putJson("/api/v1/bots/b1/regressions/{$id}", ['name' => '새 이름'])->assertOk()->assertJsonPath('data.name', '새 이름')->assertJsonPath('data.steps.1.expect.say.0', '바뀐 안내');

        $this->deleteJson("/api/v1/bots/b2/regressions/{$id}")->assertNotFound();
        $this->deleteJson("/api/v1/bots/b1/regressions/{$id}")->assertOk();
        $this->getJson('/api/v1/bots/b1/regressions')->assertJsonCount(0, 'data');
    }

    public function test_empty_groups_keep_their_shape_so_the_preview_accepts_a_rerun(): void
    {
        $sample = $this->sample();
        $sample['start']['vars'] = new \stdClass;
        $sample['steps'][1]['input'] = ['type' => 'form', 'values' => new \stdClass];
        $this->postJson('/api/v1/bots/b1/regressions', $sample)->assertCreated();
        $raw = $this->getJson('/api/v1/bots/b1/regressions')->assertOk()->getContent();
        $this->assertStringContainsString('"vars":{}', (string) $raw);
        $this->assertStringContainsString('"values":{}', (string) $raw);

        // 목록 [] 으로 와도 묶음으로 바꿔 둔다
        $sample['start']['vars'] = [];
        $this->postJson('/api/v1/bots/b1/regressions', $sample)->assertCreated()->assertJsonPath('data.start.vars', []);
        $this->assertStringContainsString('"vars":{}', (string) $this->getJson('/api/v1/bots/b1/regressions')->getContent());
    }

    public function test_the_shape_is_checked_with_sentences(): void
    {
        $noName = $this->sample('');
        $this->postJson('/api/v1/bots/b1/regressions', $noName)->assertStatus(422)->assertJsonPath('errors.name.0', '시험 이름은 1~80자로 넣어 주세요.');

        $noSteps = $this->sample();
        $noSteps['steps'] = [];
        $this->postJson('/api/v1/bots/b1/regressions', $noSteps)->assertStatus(422)->assertJsonPath('errors.steps.0', '턴은 1~50개여야 합니다.');

        $emptyInput = $this->sample();
        $emptyInput['steps'][1]['input'] = null;
        $this->postJson('/api/v1/bots/b1/regressions', $emptyInput)->assertStatus(422)->assertJsonPath('errors.steps.0', '2번째 턴에 입력이 없습니다. 입력 없는 턴은 대화를 여는 첫 턴뿐입니다.');

        $badExpect = $this->sample();
        $badExpect['steps'][0]['expect']['nodes'] = 'm1';
        $this->postJson('/api/v1/bots/b1/regressions', $badExpect)->assertStatus(422);
    }

    public function test_tests_per_bot_are_limited(): void
    {
        for ($i = 0; $i < RegressionController::LIMITS['tests']; $i++) {
            $this->postJson('/api/v1/bots/b1/regressions', $this->sample("시험 {$i}"))->assertCreated();
        }
        $this->postJson('/api/v1/bots/b1/regressions', $this->sample('하나 더'))->assertStatus(422);
    }

    public function test_saving_is_blocked_in_the_read_only_demo(): void
    {
        config(['demo.read_only' => true]);
        $this->postJson('/api/v1/bots/b1/regressions', $this->sample())->assertForbidden();
        $this->getJson('/api/v1/bots/b1/regressions')->assertOk();
    }
}
