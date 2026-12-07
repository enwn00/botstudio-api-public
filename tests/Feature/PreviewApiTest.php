<?php

namespace Tests\Feature;

use App\Models\BotRelease;
use App\Models\Flow;
use App\Models\KnowledgeDoc;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 미리보기 — 관리자 테스트 탭의 초안을 대화 실행 서비스로 넘기는 중계(R4). */
class PreviewApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-for-tests-0123456789';

    private const SESSION = 'p0123456789abcdef0123456789abcdef';

    private function runtimeAnswers(array $body, int $status = 200): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response($body, $status)]);
    }

    public function test_starting_a_preview_sends_the_drafts_from_the_editor_with_the_internal_secret(): void
    {
        $this->runtimeAnswers(['sessionId' => self::SESSION, 'messages' => [], 'wait' => null, 'ended' => false, 'debug' => ['trace' => []]], 201);
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);
        $edited = FlowFactory::startOnlyGraph('환불 요청');

        $response = $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", [
            'flows' => [['id' => 'f_change', 'name' => '예약 변경(고치는 중)', 'kind' => '일반', 'active' => false, 'graph' => $edited]],
            'from' => 'f_change',
            'toolResults' => ['member_find' => '대상 없음'],
        ]);

        $response->assertCreated()->assertJsonPath('data.sessionId', self::SESSION);
        Http::assertSent(function (Request $request) use ($flow): bool {
            $flowSent = $request['snapshot']['flows'][0];

            return $request->url() === 'http://runtime.test/internal/preview/sessions'
                && $request->hasHeader('X-Internal-Secret', self::SECRET)
                && $request['snapshot']['botId'] === $flow->bot_id
                && ! array_key_exists('release', $request['snapshot'])
                && $flowSent['name'] === '예약 변경(고치는 중)'
                && $flowSent['active'] === false
                && $flowSent['graph']['nodes'][0]['cfg']['intent'] === '환불 요청'
                && $request['from'] === 'f_change'
                && $request['toolResults'] === ['member_find' => '대상 없음'];
        });
    }

    public function test_preview_uses_the_sent_customer_name_or_the_saved_one(): void
    {
        $this->runtimeAnswers(['sessionId' => self::SESSION, 'messages' => [], 'wait' => null, 'ended' => false, 'debug' => ['trace' => []]], 201);
        $flow = Flow::factory()->create(['flow_key' => 'f_change', 'customer_name' => '예약 바꾸기']);
        $draft = ['id' => 'f_change', 'name' => '예약 변경', 'kind' => '일반', 'active' => true, 'graph' => FlowFactory::startOnlyGraph('환불 요청')];
        foreach ([[$draft, '예약 바꾸기'], [[...$draft, 'customerName' => '날짜 바꾸기'], '날짜 바꾸기'], [[...$draft, 'customerName' => ' '], null]] as [$sent, $expected]) {
            $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['flows' => [$sent]])->assertCreated();
            Http::assertSent(fn (Request $request): bool => ($request['snapshot']['flows'][0]['customerName'] ?? null) === $expected);
        }
    }

    public function test_without_drafts_the_saved_drafts_are_used_not_the_live_graph(): void
    {
        $this->runtimeAnswers(['sessionId' => self::SESSION], 201);
        $flow = Flow::factory()->create([
            'flow_key' => 'f_change',
            'graph' => FlowFactory::startOnlyGraph('초안 인텐트'),
            'live_version' => 1,
            'live_graph' => FlowFactory::startOnlyGraph('운영 인텐트'),
        ]);

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])->assertCreated();

        Http::assertSent(fn (Request $request): bool => $request['snapshot']['flows'][0]['graph']['nodes'][0]['cfg']['intent'] === '초안 인텐트'
            && $request['toolResults'] === []);
    }

    public function test_the_preview_carries_draft_knowledge_including_unpublished_documents(): void
    {
        $this->runtimeAnswers(['sessionId' => self::SESSION], 201);
        $flow = Flow::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $flow->bot_id, 'doc_key' => 'draft_doc', 'title' => '초안 문서', 'body' => '## 주차
2시간 무료']);

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])->assertCreated();

        Http::assertSent(fn (Request $request): bool => $request['snapshot']['knowledge']['docs'][0]['id'] === 'draft_doc'
            && $request['snapshot']['knowledge']['chunks'][0]['heading'] === '초안 문서 › 주차');
    }

    public function test_a_preview_does_not_create_a_release(): void
    {
        $this->runtimeAnswers(['sessionId' => self::SESSION], 201);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])->assertCreated();

        $this->assertSame(0, BotRelease::query()->count());
    }

    public function test_input_is_forwarded_with_changed_tool_results(): void
    {
        $this->runtimeAnswers(['messages' => [], 'wait' => null, 'ended' => true, 'debug' => ['trace' => []]]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/".self::SESSION.'/input', [
            'input' => ['type' => 'text', 'text' => '안녕하세요'],
            'toolResults' => ['handoff' => '상담 시간 아님'],
        ])->assertOk()->assertJsonPath('data.ended', true);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/sessions/'.self::SESSION.'/input'
            && $request['input'] === ['type' => 'text', 'text' => '안녕하세요']
            && $request['toolResults'] === ['handoff' => '상담 시간 아님']);
    }

    public function test_a_malformed_session_id_is_not_forwarded(): void
    {
        $this->runtimeAnswers([]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/not-a-session/input", ['input' => ['type' => 'text', 'text' => '안녕']])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_node_preview_sends_the_unsaved_node_and_trial_values(): void
    {
        $this->runtimeAnswers(['messages' => [], 'port' => '고름', 'trace' => []]);
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);
        $node = ['id' => 'l', 'type' => 'list', 'title' => '고르기', 'cfg' => ['from' => 'var', 'source' => 'items', 'html' => '<b>{name}</b>']];

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/node", ['node' => $node, 'vars' => ['items' => [['name' => '강남점']]]])
            ->assertOk()->assertJsonPath('data.port', '고름');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/node'
            && $request['node']['cfg']['html'] === '<b>{name}</b>'
            && $request['vars'] === ['items' => [['name' => '강남점']]]
            && ! array_key_exists('fetch', $request->data())
            && $request['snapshot']['botId'] === $flow->bot_id);
    }

    public function test_node_preview_only_takes_list_or_web_nodes(): void
    {
        $this->runtimeAnswers([]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/node", ['node' => ['type' => 'message', 'cfg' => ['text' => 'x']]])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_tool_trial_sends_the_tool_and_inputs_with_saved_settings(): void
    {
        $this->runtimeAnswers(['result' => '성공', 'vars' => ['products' => []]]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/tool", ['tool' => 'shop_search', 'inputs' => ['검색어' => '코트']])
            ->assertOk()->assertJsonPath('data.result', '성공');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/tool'
            && $request['tool'] === 'shop_search' && $request['inputs'] === ['검색어' => '코트']);
    }

    public function test_tool_trial_passes_the_response_view_through_like_the_options_trial(): void
    {
        // 제출 시 검증 · 단계 검증 설정의 [시험 호출] — 출처 시험 호출과 같은 status · body · bodyCut
        $this->runtimeAnswers(['result' => '성공', 'vars' => [], 'status' => 200, 'body' => ['result' => 'OK', 'company' => ['name' => '주식회사 가람']], 'bodyCut' => true]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/tool", ['tool' => 'sample_company', 'inputs' => ['회사명' => '(주)가람']])
            ->assertOk()->assertJsonPath('data.status', 200)->assertJsonPath('data.body.company.name', '주식회사 가람')->assertJsonPath('data.bodyCut', true);
    }

    public function test_options_trial_sends_the_field_and_inputs_with_saved_settings(): void
    {
        $this->runtimeAnswers(['state' => 'ok', 'count' => 2, 'choices' => [['value' => 'GN', 'label' => '강남점']]]);
        $flow = Flow::factory()->create();
        $field = ['key' => 'branch', 'type' => 'select', 'source' => ['tool' => 'sample_branches', 'inputs' => ['지역' => 'region'], 'list' => 'branches', 'value' => 'code', 'label' => 'name']];

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/options", ['field' => $field, 'inputs' => ['지역' => 'SEOUL']])
            ->assertOk()->assertJsonPath('data.count', 2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/options'
            && $request['field']['source']['tool'] === 'sample_branches' && $request['inputs'] === ['지역' => 'SEOUL'] && ! isset($request['fetch']) && isset($request['snapshot']));
    }

    public function test_options_trial_passes_the_new_source_fields_and_the_response_view_through(): void
    {
        $this->runtimeAnswers(['state' => 'error', 'count' => 0, 'choices' => [], 'why' => '200 · 성공 조건 불일치(result.code = 3)', 'status' => 200, 'body' => ['result' => ['code' => 3]], 'bodyCut' => true]);
        $flow = Flow::factory()->create();
        $field = ['key' => 'branch', 'type' => 'select', 'source' => ['tool' => 'sample_branches', 'inputs' => [], 'list' => 'branches', 'value' => 'code', 'label' => 'name',
            'ok' => ['path' => 'result.code', 'value' => '0'], 'keep' => [['path' => 'tel', 'key' => 'branch_tel']]]];

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/options", ['field' => $field])
            ->assertOk()->assertJsonPath('data.status', 200)->assertJsonPath('data.body.result.code', 3)->assertJsonPath('data.bodyCut', true);
        Http::assertSent(fn (Request $request): bool => $request['field']['source']['ok'] === ['path' => 'result.code', 'value' => '0']
            && $request['field']['source']['keep'] === [['path' => 'tel', 'key' => 'branch_tel']]);
    }

    public function test_address_trial_sends_the_field_and_trimmed_query_with_saved_settings(): void
    {
        $this->runtimeAnswers(['state' => 'ok', 'count' => 1, 'rows' => [['road' => '서울 가람구 누리로 12', 'zip' => '00101', 'sub' => '']], 'status' => 200, 'body' => ['results' => []]]);
        $flow = Flow::factory()->create();
        $field = ['key' => 'home', 'type' => 'address', 'search' => ['tool' => 'sample_address', 'input' => '검색어', 'list' => 'results', 'road' => 'road', 'zip' => 'zip', 'sub' => 'jibun']];

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/address", ['field' => $field, 'query' => '  누리  '])
            ->assertOk()->assertJsonPath('data.rows.0.zip', '00101')->assertJsonPath('data.status', 200);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/address'
            && $request['field']['search']['tool'] === 'sample_address' && $request['query'] === '누리' && ! isset($request['fetch']) && isset($request['snapshot']));
    }

    public function test_address_trial_needs_a_search_tool_and_a_query_of_two_to_sixty_letters(): void
    {
        $this->runtimeAnswers([]);
        $flow = Flow::factory()->create();
        $field = ['key' => 'home', 'type' => 'address', 'search' => ['tool' => 'sample_address', 'input' => '검색어', 'road' => 'road']];
        $url = "/api/v1/bots/{$flow->bot_id}/preview/address";

        $this->postJson($url, ['field' => ['key' => 'home', 'type' => 'address'], 'query' => '누리'])->assertUnprocessable()->assertJsonValidationErrors('field');
        $this->postJson($url, ['field' => $field, 'query' => ' 누 '])->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->postJson($url, ['field' => $field, 'query' => str_repeat('가', 61)])->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->postJson($url, ['field' => $field, 'query' => ['누리']])->assertUnprocessable()->assertJsonValidationErrors('query');
        Http::assertNothingSent();
    }

    public function test_options_trial_needs_a_field_with_a_tool(): void
    {
        $this->runtimeAnswers([]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/options", ['field' => ['key' => 'x', 'type' => 'select']])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_classify_sends_the_texts_with_a_draft_snapshot(): void
    {
        $this->runtimeAnswers(['results' => [['text' => '예약 변경할게요', 'kind' => 'intent']]]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/classify", ['texts' => ['예약 변경할게요']])
            ->assertOk()->assertJsonPath('data.results.0.kind', 'intent');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/classify'
            && $request['texts'] === ['예약 변경할게요']
            && $request['snapshot']['intents'][0]['examples'] === ['예약 변경할게요']);
    }

    public function test_malformed_draft_flows_are_refused_before_reaching_the_runtime(): void
    {
        $this->runtimeAnswers([]);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['flows' => [['id' => 'bad key!', 'name' => 'x', 'kind' => '일반', 'graph' => FlowFactory::startOnlyGraph()]]])
            ->assertUnprocessable()->assertJsonValidationErrors('flows');

        Http::assertNothingSent();
    }

    public function test_the_runtimes_refusal_is_passed_on_as_a_readable_message(): void
    {
        $this->runtimeAnswers(['message' => '미리보기 스냅샷의 모양이 맞지 않습니다.', 'errors' => ['nlu 는 0 < ask < ok ≤ 1 이어야 합니다.']], 422);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('message', '미리보기 스냅샷의 모양이 맞지 않습니다.')
            ->assertJsonPath('errors.runtime.0', 'nlu 는 0 < ask < ok ≤ 1 이어야 합니다.');
    }

    public function test_when_the_runtime_is_down_the_admin_gets_a_readable_message(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])
            ->assertStatus(503)
            ->assertJsonPath('message', '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.');
    }

    public function test_a_secret_mismatch_is_reported_as_a_configuration_problem(): void
    {
        $this->runtimeAnswers(['message' => '내부 호출에는 올바른 X-Internal-Secret 이 필요합니다.'], 401);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])
            ->assertStatus(502)
            ->assertJsonPath('message', '설계 서비스와 대화 실행 서비스의 내부 비밀(INTERNAL_SECRET)이 맞지 않습니다.');
    }

    public function test_the_search_test_sends_the_question_with_draft_knowledge(): void
    {
        $this->runtimeAnswers(['hits' => [['heading' => '초안 문서 › 주차', 'cosine' => 0.61]], 'reply' => null, 'notes' => []]);
        $flow = Flow::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $flow->bot_id, 'doc_key' => 'draft_doc', 'title' => '초안 문서', 'body' => "## 주차\n2시간 무료"]);

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/knowledge", ['query' => '주차 되나요?', 'minScore' => 0.5])
            ->assertOk()->assertJsonPath('data.hits.0.heading', '초안 문서 › 주차');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/knowledge'
            && $request['query'] === '주차 되나요?' && $request['minScore'] === 0.5
            && $request['snapshot']['knowledge']['docs'][0]['id'] === 'draft_doc');
    }

    /** 봇 테스트가 받는 대화 응답 — 실행 서비스가 주는 모양을 줄인 것 */
    private const TEST_VIEW = [
        'sessionId' => self::SESSION, 'messages' => [], 'wait' => null, 'ended' => false,
        'debug' => ['trace' => [['kind' => '시작', 'text' => '「시작 인사」']], 'vars' => ['member_no' => 'M-1'], 'at' => ['flow' => 'f_welcome', 'node' => 'n1'], 'stack' => [], 'toolResults' => []],
        'turn' => ['input' => null, 'nlu' => null, 'path' => [], 'flows' => ['f_welcome'], 'trace' => []],
        'context' => ['saved' => ['member_no' => 'M-1'], 'system' => [], 'note' => ''],
    ];

    public function test_the_bot_test_sends_start_variables_and_test_inputs_and_passes_logs_to_a_signed_in_admin(): void
    {
        $this->runtimeAnswers(self::TEST_VIEW, 201);
        $flow = Flow::factory()->create();

        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['vars' => ['member_no' => 'M-1'], 'caller' => '01012345678', 'customerId' => 'C-9', 'startCode' => 'event'])
            ->assertCreated()
            ->assertJsonPath('data.turn.flows.0', 'f_welcome')
            ->assertJsonPath('data.context.saved.member_no', 'M-1')
            ->assertJsonPath('data.debug.vars.member_no', 'M-1');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/preview/sessions'
            && $request['vars'] === ['member_no' => 'M-1'] && $request['caller'] === '01012345678' && $request['customerId'] === 'C-9' && $request['startCode'] === 'event');
    }

    public function test_logs_and_variables_are_left_out_without_an_admin_login(): void
    {
        config(['demo.read_only' => true]);
        Auth::logout();
        $this->runtimeAnswers(self::TEST_VIEW, 201);
        $flow = Flow::factory()->create();

        $data = $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions", ['from' => ''])->assertCreated()->json('data');

        $this->assertArrayNotHasKey('turn', $data);
        $this->assertArrayNotHasKey('context', $data);
        $this->assertSame([], $data['debug']['trace']);
        $this->assertSame([], $data['debug']['vars']);
        $this->assertSame('f_welcome', $data['debug']['at']['flow'], '지금 노드는 남는다');
        $this->postJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/".self::SESSION.'/input', ['input' => ['type' => 'text', 'text' => '안녕']])
            ->assertJsonMissingPath('data.turn')->assertJsonPath('data.debug.trace', []);
    }

    public function test_closing_the_bot_test_tells_the_runtime_to_drop_the_conversation(): void
    {
        $this->runtimeAnswers([], 204);
        $flow = Flow::factory()->create();

        $this->deleteJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/".self::SESSION)->assertNoContent();
        $this->deleteJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/not-a-session")->assertNoContent();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'http://runtime.test/internal/preview/sessions/'.self::SESSION
            && $request->header('X-Internal-Secret') === [self::SECRET]);
    }

    public function test_the_read_only_demo_may_close_its_bot_test(): void
    {
        config(['demo.read_only' => true]);
        Auth::logout();
        $this->runtimeAnswers([], 204);
        $flow = Flow::factory()->create();

        $this->deleteJson("/api/v1/bots/{$flow->bot_id}/preview/sessions/".self::SESSION)->assertNoContent();
        $this->deleteJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}")->assertForbidden();
    }
}
