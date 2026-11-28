<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Support\Drafting\DraftModel;
use App\Support\Drafting\ScenarioDrafter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 말로 만들기 — 언어 모델이 만든 그래프를 서버의 공개 검사로 보고, 막히면 오류를 넣어 다시 만든다. 모델은 가짜로 바꾼다. */
class AiDraftApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOOLS = [
        ['id' => 'member_find', 'name' => '회원 찾기', 'inputs' => [['label' => '회원 유형', 'req' => true]], 'outputs' => [['key' => 'member_no', 'label' => '회원번호']], 'results' => ['성공', '대상 없음', '시스템 오류']],
    ];

    /** 정해 둔 답을 차례로 돌려주는 가짜 모델. 받은 요청(prompt)을 모아 둔다 */
    private function fakeModel(array $answers): object
    {
        $model = new class($answers) implements DraftModel
        {
            public array $prompts = [];

            public function __construct(private array $answers) {}

            public function complete(string $system, string $prompt, array $schema): array
            {
                $this->prompts[] = $prompt;

                return array_shift($this->answers) ?? ['text' => '{}', 'stop' => 'end_turn', 'model' => 'fake'];
            }
        };
        $this->app->instance(DraftModel::class, $model);

        return $model;
    }

    private static function graph(array $nodes, array $edges = []): array
    {
        return ['text' => json_encode(['name' => '회원 확인', 'intent' => '예약 변경', 'nodes' => $nodes, 'edges' => $edges], JSON_UNESCAPED_UNICODE), 'stop' => 'end_turn', 'model' => 'claude-opus-5-5'];
    }

    private static function node(string $id, string $type, string $title, array $cfg, string $missing = ''): array
    {
        return ['id' => $id, 'type' => $type, 'title' => $title, 'cfg_json' => json_encode($cfg === [] ? new \stdClass : $cfg, JSON_UNESCAPED_UNICODE), 'missing' => $missing];
    }

    public function test_the_drafter_leaves_web_content_and_list_templates_to_the_admin(): void
    {
        $this->assertNotContains('web', ScenarioDrafter::NODE_TYPES, '웹 콘텐츠 노드는 말로 만들지 않는다');
        $this->assertStringContainsString('웹 콘텐츠(페이지 가져오기) 노드는 만들지 않습니다', ScenarioDrafter::SYSTEM);
        $this->assertStringContainsString('목록은 위 모양(보여 줄 칸 고르기)으로만 만듭니다', ScenarioDrafter::SYSTEM);
    }

    public function test_a_valid_draft_comes_back_as_a_graph_with_a_log(): void
    {
        $bot = Bot::factory()->create();
        $this->fakeModel([self::graph(
            [self::node('n1', 'start', '시작', ['intent' => '예약 변경']), self::node('n2', 'form', '회원 유형', ['title' => '회원 확인', 'desc' => '', 'fields' => [['key' => 'member_type', 'label' => '회원 유형', 'type' => 'radio', 'required' => true, 'options' => ['개인', '법인'], 'visible' => null]]]), self::node('n3', 'tool', '회원 찾기', ['part' => 'member_find', 'inputs' => ['회원 유형' => 'member_type']])],
            [['from' => 'n1', 'port' => '다음', 'to' => 'n2'], ['from' => 'n2', 'port' => '완료', 'to' => 'n3']],
        )]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '회원 유형을 받아 회원을 찾아 줘', 'tools' => self::TOOLS]);

        $response->assertOk()
            ->assertJsonPath('data.intent', '예약 변경')
            ->assertJsonPath('data.graph.nodes.2.cfg.part', 'member_find')
            ->assertJsonPath('data.graph.edges.1.port', '완료')
            ->assertJsonPath('data.log.0.1', 'API 도구 1개와 인텐트 1개를 읽었습니다')
            ->assertJsonPath('data.log.1.1', '초안을 만들었습니다 (노드 3개)');
    }

    public function test_a_draft_blocked_by_the_publish_check_is_made_again_with_the_errors(): void
    {
        $bot = Bot::factory()->create();
        $start = self::node('n1', 'start', '시작', ['intent' => '예약 변경']);
        $model = $this->fakeModel([
            self::graph([$start, self::node('n2', 'tool', '회원 찾기', ['part' => 'member_find', 'inputs' => []])], [['from' => 'n1', 'port' => '다음', 'to' => 'n2']]),
            self::graph([$start, self::node('n2', 'set', '유형', ['key' => 'member_type', 'value' => '개인']), self::node('n3', 'tool', '회원 찾기', ['part' => 'member_find', 'inputs' => ['회원 유형' => 'member_type']])], [['from' => 'n1', 'port' => '다음', 'to' => 'n2'], ['from' => 'n2', 'port' => '다음', 'to' => 'n3']]),
        ]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '회원을 찾아 줘', 'tools' => self::TOOLS]);

        $response->assertOk()
            ->assertJsonPath('data.log.1.0', 'err')
            ->assertJsonPath('data.log.2.1', '검증 2차 통과 (노드 3개, 다시 만들기 1회)');
        $this->assertCount(2, $model->prompts);
        $this->assertStringContainsString('필수 입력 「회원 유형」에 넣을 변수가 연결되지 않았습니다', $model->prompts[1], '두 번째 요청에 검사 오류를 넣는다');
    }

    public function test_a_missing_tool_is_left_as_an_empty_tool_node_not_invented(): void
    {
        $bot = Bot::factory()->create();
        $this->fakeModel([self::graph(
            [self::node('n1', 'start', '시작', ['intent' => '예약 변경']), self::node('n2', 'tool', '결제 취소', ['part' => '', 'inputs' => []], '결제 취소')],
            [['from' => 'n1', 'port' => '다음', 'to' => 'n2']],
        )]);

        $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '결제를 취소해 줘', 'tools' => self::TOOLS])
            ->assertOk()
            ->assertJsonPath('data.graph.nodes.1.missing', '결제 취소')
            ->assertJsonPath('data.log.2', ['stop', '「결제 취소」에 맞는 도구가 없습니다. 지어내지 않고 빈 도구 노드로 남겼습니다']);
    }

    public function test_giving_up_after_retries_explains_why(): void
    {
        $bot = Bot::factory()->create();
        $broken = ['text' => 'not json', 'stop' => 'end_turn', 'model' => 'fake'];
        $this->fakeModel([$broken, $broken, $broken]);

        $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '아무거나', 'tools' => []])
            ->assertUnprocessable()
            ->assertJsonPath('message', '검사를 통과하는 초안을 만들지 못했습니다(3번 시도). 문장을 더 자세히 적어 주세요.');
    }

    public function test_a_refusal_is_reported(): void
    {
        $bot = Bot::factory()->create();
        $this->fakeModel([['text' => '', 'stop' => 'refusal', 'model' => 'fake']]);

        $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '시나리오', 'tools' => []])
            ->assertUnprocessable()->assertJsonPath('message', '언어 모델이 이 요청을 거절했습니다. 문장을 바꿔 다시 시도해 주세요.');
    }

    public function test_without_a_key_the_feature_says_it_is_unavailable(): void
    {
        $bot = Bot::factory()->create();

        $this->postJson("/api/v1/bots/{$bot->id}/ai/draft", ['prompt' => '시나리오'])
            ->assertStatus(503)->assertJsonPath('message', '언어 모델 키(ANTHROPIC_API_KEY)가 없어 말로 만들기를 쓸 수 없습니다.');
    }
}
