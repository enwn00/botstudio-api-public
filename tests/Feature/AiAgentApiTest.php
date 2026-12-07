<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAiAgentConfirmed;
use App\Models\AiAgentToken;
use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Models\KnowledgeDoc;
use App\Models\RegressionTest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AI 봇 만들기의 도구 경로(AIB-C · AIB-26) — 실행 하나에만 쓰는 토큰으로 그 봇의 초안만 바꾼다.
 * 토큰으로 관리자 API(공개 · 학습 · 삭제 · 설정)를 부르면 403, 다른 봇이면 403, 토큰이 없거나 지났으면 401.
 */
class AiAgentApiTest extends TestCase
{
    use RefreshDatabase;

    /** 대화 실행 서비스가 부르는 것처럼 — 관리자 로그인 없이 토큰만 싣는다 */
    protected bool $signedIn = false;

    private const SECRET = 'test-internal-secret-0123456789';

    private const GRAPH = [
        'nodes' => [
            ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '환불 요청'], 'x' => 0, 'y' => 0],
            ['id' => 'n2', 'type' => 'message', 'title' => '안내', 'cfg' => ['text' => '환불은 마이페이지에서 신청할 수 있어요.'], 'x' => 260, 'y' => 0],
        ],
        'edges' => [['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2']],
    ];

    /**
     * 기본은 관리자가 계획을 확인한 실행의 토큰(쓰기가 열림)
     *
     * @return array{0: Bot, 1: string, 2: AiAgentToken}
     */
    private function botWithToken(bool $confirmed = true): array
    {
        $bot = Bot::factory()->create();
        [$token, $plain] = AiAgentToken::issue($bot);
        if ($confirmed) {
            $token->forceFill(['confirmed_at' => now()])->save();
        }

        return [$bot, $plain, $token];
    }

    /** @param  array<string, mixed>  $body */
    private function agent(string $method, string $url, string $plain, array $body = []): TestResponse
    {
        return $this->json($method, $url, $body, [AiAgentToken::HEADER => $plain]);
    }

    public function test_the_token_cannot_call_admin_api_including_publish_delete_and_train(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $doc = KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'refund', 'title' => '환불', 'body' => '환불 안내']);
        $calls = [
            ['POST', "/api/v1/bots/{$bot->id}/flows/{$flow->flow_key}/publish"],
            ['POST', "/api/v1/bots/{$bot->id}/knowledge/{$doc->doc_key}/publish"],
            ['POST', "/api/v1/bots/{$bot->id}/release/deliver"],
            ['POST', "/api/v1/bots/{$bot->id}/train"],
            ['DELETE', "/api/v1/bots/{$bot->id}/flows/{$flow->flow_key}"],
            ['DELETE', "/api/v1/bots/{$bot->id}/knowledge/{$doc->doc_key}"],
            ['PATCH', "/api/v1/bots/{$bot->id}"],
            ['GET', '/api/v1/bots'],
            ['PUT', '/api/v1/ai-builder/settings'],
            ['POST', "/api/v1/bots/{$bot->id}/ai-builder/runs"],
        ];
        foreach ($calls as [$method, $url]) {
            $this->agent($method, $url, $plain)->assertForbidden()->assertJson(['message' => 'AI 봇 만들기 토큰으로는 관리자 API 를 부를 수 없습니다.']);
        }
        // 로그인한 관리자의 쿠키가 함께 있어도 토큰을 실으면 막는다
        $this->actingAs((new User)->forceFill(['id' => 1, 'name' => '관리자', 'email' => 'a@example.test']));
        $this->agent('POST', "/api/v1/bots/{$bot->id}/flows/{$flow->flow_key}/publish", $plain)->assertForbidden();
        $this->assertNull($flow->fresh()->live_version);
    }

    public function test_agent_routes_need_a_usable_token_for_that_bot(): void
    {
        [$bot, $plain, $token] = $this->botWithToken();
        $other = Bot::factory()->create();

        $this->getJson("/api/v1/ai-agent/bots/{$bot->id}")->assertUnauthorized();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", 'aib_'.str_repeat('x', 48))->assertUnauthorized();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$other->id}", $plain)->assertForbidden();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertOk()->assertJsonPath('data.name', $bot->name);

        $token->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertUnauthorized();
        $token->forceFill(['expires_at' => now()->addHour(), 'revoked_at' => now()])->save();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertUnauthorized();
    }

    public function test_writes_are_refused_until_the_admin_confirms_the_plan_but_reads_work(): void
    {
        [$bot, $plain, $token] = $this->botWithToken(confirmed: false);
        $base = "/api/v1/ai-agent/bots/{$bot->id}";
        $before = [$bot->entities, $bot->intents, $bot->evals];
        $graph = ['nodes' => [['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '환불 요청'], 'x' => 0, 'y' => 0]], 'edges' => []];
        $writes = [
            ['POST', '/entities', ['entities' => [['id' => 'order_no', 'name' => '주문번호', 'type' => 'regex', 'values' => [], 'pattern' => '[0-9]+', 'desc' => '']]]],
            ['POST', '/intents', ['intents' => [['name' => '환불 요청', 'desc' => '', 'examples' => ['환불'], 'answer' => '', 'slots' => []]]]],
            ['POST', '/flows', ['id' => 'ai_x', 'name' => '환불', 'kind' => 'scenario', 'graph' => $graph]],
            ['PUT', '/flows/ai_x', ['name' => '환불', 'graph' => $graph]],
            ['POST', '/knowledge', ['title' => '환불 규정', 'body' => '7일 안에']],
            ['PUT', '/knowledge/k1', ['title' => '환불 규정', 'body' => '7일 안에']],
            ['POST', '/knowledge/url', ['url' => 'https://example.com/refund.pdf']],
            ['POST', '/evals', ['evals' => [['환불', '환불 요청']]]],
        ];
        foreach ($writes as [$method, $path, $body]) {
            $this->agent($method, $base.$path, $plain, $body)->assertStatus(409)->assertJsonPath('message', RequireAiAgentConfirmed::MESSAGE);
        }
        $bot->refresh();
        $this->assertSame($before, [$bot->entities, $bot->intents, $bot->evals]);
        $this->assertSame(0, Flow::query()->where('bot_id', $bot->id)->count());
        $this->assertSame(0, KnowledgeDoc::query()->where('bot_id', $bot->id)->count());

        // 읽기는 확인 전에도 된다
        $this->agent('GET', $base, $plain)->assertOk();
        $doc = KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'k1', 'title' => '배송 안내', 'body' => '이틀 안에 보냅니다.', 'position' => 0]);
        $this->agent('GET', $base.'/knowledge/k1', $plain)->assertOk()->assertJson(['data' => ['id' => 'k1', 'title' => '배송 안내', 'body' => '이틀 안에 보냅니다.', 'published' => false]]);
        $this->agent('GET', $base.'/knowledge/nope', $plain)->assertNotFound();
        $other = Bot::factory()->create();
        KnowledgeDoc::query()->create(['bot_id' => $other->id, 'doc_key' => 'k2', 'title' => '남의 문서', 'body' => '비밀', 'position' => 0]);
        $this->agent('GET', $base.'/knowledge/k2', $plain)->assertNotFound();
        $this->assertNotNull($doc->id);

        // 확인하면 열린다
        $token->forceFill(['confirmed_at' => now()])->save();
        $this->agent('POST', $base.'/entities', $plain, $writes[0][2])->assertOk();
    }

    public function test_rotating_keeps_what_the_run_made_and_its_confirmation_but_retires_the_old_text(): void
    {
        [$bot, $plain, $token] = $this->botWithToken();
        $token->remember('flows', 'ai_x');
        $fresh = $token->rotate();
        $this->assertNotSame($plain, $fresh);
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertUnauthorized();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $fresh)->assertOk();
        $token->refresh();
        $this->assertTrue($token->made('flows', 'ai_x'));
        $this->assertNotNull($token->confirmed_at);
        // 회수된 토큰도 이어 가기에서 다시 살아난다
        $token->revoke();
        $again = $token->rotate();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $again)->assertOk();
    }

    public function test_the_token_is_stored_only_as_a_hash(): void
    {
        [, $plain, $token] = $this->botWithToken();
        $this->assertStringStartsWith('aib_', $plain);
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertStringNotContainsString($plain, json_encode(AiAgentToken::query()->get()->map->getAttributes()->all()));
    }

    public function test_entities_can_only_be_added(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $url = "/api/v1/ai-agent/bots/{$bot->id}/entities";
        $order = ['id' => 'order_no', 'name' => '주문번호', 'type' => 'regex', 'values' => [], 'pattern' => '[0-9]{8}'];

        $this->agent('POST', $url, $plain, ['entities' => [$order]])->assertOk()->assertJsonPath('data.added', ['order_no']);
        $this->assertSame('order_no', $bot->fresh()->entities[0]['id']);
        // 있는 엔터티를 바꾸려 하면 막는다(저장하면 바로 고객에게 나가므로)
        $this->agent('POST', $url, $plain, ['entities' => [[...$order, 'pattern' => '[0-9]{10}']]])
            ->assertUnprocessable()->assertJsonFragment(['message' => '이미 있는 엔터티 「주문번호」(order_no)는 관리자가 고칩니다. 새 엔터티만 더할 수 있습니다.']);
        // 서버 검사(엔터티 ID 모양)는 관리자 저장과 같다
        $this->agent('POST', $url, $plain, ['entities' => [['id' => 'Bad Id', 'name' => '잘못', 'type' => 'list', 'values' => []]]])->assertUnprocessable();
    }

    public function test_intents_are_added_untrained_and_existing_intents_only_gain_examples(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $url = "/api/v1/ai-agent/bots/{$bot->id}/intents";

        $this->agent('POST', $url, $plain, ['intents' => [
            ['name' => '환불 요청', 'desc' => '환불하고 싶다는 말', 'examples' => ['환불하고 싶어요', '돈 돌려받고 싶어요']],
            ['name' => '예약 변경', 'desc' => '', 'answer' => '', 'slots' => [], 'examples' => ['날짜 바꿀래요']],
        ]])->assertOk()->assertJsonPath('data.added', ['환불 요청'])->assertJsonPath('data.extended', ['예약 변경']);

        $intents = collect($bot->fresh()->intents)->keyBy('name');
        $this->assertSame([false, false], array_column($intents['환불 요청']['examples'], 'trained'));
        $this->assertEqualsCanonicalizing(['예약 변경할게요' => true, '날짜 바꿀래요' => false], array_column($intents['예약 변경']['examples'], 'trained', 'text'));
        // 학습하지 않은 예시는 고객에게 나가는 릴리스에 실리지 않는다
        $live = collect(BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->firstOrFail()->snapshot->intents)->keyBy('name');
        $this->assertSame([], $live['환불 요청']->examples);
        $this->assertSame(['예약 변경할게요'], $live['예약 변경']->examples);

        $this->agent('POST', $url, $plain, ['intents' => [['name' => '예약 변경', 'answer' => '바꿔 드릴게요']]])
            ->assertUnprocessable()->assertJsonFragment(['message' => '있는 인텐트 「예약 변경」의 answer 는 관리자가 고칩니다. 예시만 더할 수 있습니다.']);
    }

    public function test_flows_are_created_as_drafts_and_only_flows_of_this_run_can_be_changed(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $theirs = Flow::factory()->create(['bot_id' => $bot->id]);

        $made = $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/flows", $plain, ['id' => 'refund', 'name' => '환불 접수', 'kind' => 'scenario', 'graph' => self::GRAPH])
            ->assertCreated()->json('data');
        $flow = Flow::query()->where('bot_id', $bot->id)->where('flow_key', 'refund')->firstOrFail();
        $this->assertNull($flow->live_version);

        $graph = self::GRAPH;
        $graph['nodes'][1]['cfg']['text'] = '고쳤습니다';
        $this->agent('PUT', "/api/v1/ai-agent/bots/{$bot->id}/flows/refund", $plain, ['graph' => $graph, 'baseRev' => $made['rev']])->assertOk();
        $this->assertSame('고쳤습니다', $flow->fresh()->graph->nodes[1]->cfg->text);
        $this->assertNull($flow->fresh()->live_version);
        // 봇 읽기에는 운영 판 번호가 함께 온다 — 끝 보고가 판 비교 링크에 쓴다
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertOk()->assertJsonPath('data.flows.1.liveVersion', null);
        $flow->forceFill(['live_version' => 2])->save();
        $this->agent('GET', "/api/v1/ai-agent/bots/{$bot->id}", $plain)->assertOk()
            ->assertJsonPath('data.flows.1.id', 'refund')->assertJsonPath('data.flows.1.liveVersion', 2)->assertJsonPath('data.flows.1.published', true);

        $this->agent('PUT', "/api/v1/ai-agent/bots/{$bot->id}/flows/{$theirs->flow_key}", $plain, ['graph' => self::GRAPH])
            ->assertForbidden()->assertJsonFragment(['message' => '이 실행이 만든 시나리오만 고칠 수 있습니다. 관리자가 만든 시나리오는 그대로 둡니다.']);
        $this->agent('PUT', "/api/v1/ai-agent/bots/{$bot->id}/flows/refund", $plain, ['archived' => true])->assertUnprocessable();
        // 그래프 검사는 관리자 저장과 같다
        $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/flows", $plain, ['id' => 'bad', 'name' => '잘못', 'kind' => 'scenario', 'graph' => ['nodes' => [], 'edges' => []]])->assertUnprocessable();
    }

    public function test_knowledge_docs_are_drafts_and_only_docs_of_this_run_can_be_changed(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $theirs = KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'theirs', 'title' => '관리자 문서', 'body' => '본문']);

        $doc = $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/knowledge", $plain, ['title' => '환불 규정', 'body' => "# 환불\n\n7일 안에 신청합니다."])
            ->assertCreated()->json('data');
        $this->assertNull(KnowledgeDoc::query()->where('doc_key', $doc['id'])->value('live_version'));
        $this->agent('PUT', "/api/v1/ai-agent/bots/{$bot->id}/knowledge/{$doc['id']}", $plain, ['title' => '환불 규정', 'body' => '14일 안에 신청합니다.'])->assertOk();
        $this->agent('PUT', "/api/v1/ai-agent/bots/{$bot->id}/knowledge/{$theirs->doc_key}", $plain, ['title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->assertSame('본문', $theirs->fresh()->body);
    }

    public function test_a_doc_with_an_existing_title_is_refused_unless_this_run_made_it(): void
    {
        [$bot, $plain] = $this->botWithToken();
        KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'theirs', 'title' => '환불 규정', 'body' => '관리자 본문']);
        $base = "/api/v1/ai-agent/bots/{$bot->id}";

        // 관리자 문서(또는 앞 실행이 넣은 문서)와 같은 제목 — 거절, 새 문서도 생기지 않는다
        $this->agent('POST', "{$base}/knowledge", $plain, ['title' => ' 환불 규정 ', 'body' => '새 본문'])->assertUnprocessable()
            ->assertJsonPath('errors.title.0', '이미 있는 지식 문서 「환불 규정」는 관리자가 고칩니다. 새 문서만 더할 수 있습니다(같은 제목이면 이 실행이 넣은 초안만 고칩니다).');
        $this->assertSame(1, KnowledgeDoc::query()->where('bot_id', $bot->id)->count());
        $this->assertSame('관리자 본문', KnowledgeDoc::query()->where('doc_key', 'theirs')->value('body'));

        // 이 실행이 넣은 초안과 같은 제목 — 그 초안을 고친다(문서가 늘지 않는다)
        $made = $this->agent('POST', "{$base}/knowledge", $plain, ['title' => '배송 안내', 'body' => '이틀'])->assertCreated()->json('data');
        $again = $this->agent('POST', "{$base}/knowledge", $plain, ['title' => '배송 안내', 'body' => '사흘'])->assertOk()->json('data');
        $this->assertSame($made['id'], $again['id']);
        $this->assertSame('사흘', KnowledgeDoc::query()->where('doc_key', $made['id'])->value('body'));
        $this->assertSame(2, KnowledgeDoc::query()->where('bot_id', $bot->id)->count());
    }

    public function test_url_import_with_an_existing_title_leaves_no_doc(): void
    {
        [$bot, $plain] = $this->botWithToken();
        KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'theirs', 'title' => '이용 안내', 'body' => '관리자 본문']);
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/internal/knowledge/import-url' => Http::response(['title' => '이용 안내', 'body' => '환불은 7일 안에', 'url' => 'https://example.com/guide', 'truncated' => false])]);

        $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/knowledge/url", $plain, ['url' => 'https://example.com/guide'])->assertUnprocessable()
            ->assertJsonPath('errors.title.0', '이미 있는 지식 문서 「이용 안내」는 관리자가 고칩니다. 새 문서만 더할 수 있습니다(같은 제목이면 이 실행이 넣은 초안만 고칩니다).');
        $this->assertSame(1, KnowledgeDoc::query()->where('bot_id', $bot->id)->count());
    }

    public function test_evals_are_appended_without_touching_existing_ones(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $bot->forceFill(['evals' => [['예약 바꿀래요', '예약 변경']]])->save();
        $url = "/api/v1/ai-agent/bots/{$bot->id}/evals";

        $this->agent('POST', $url, $plain, ['evals' => [['환불할래요', '환불 요청'], ['예약 바꿀래요', '예약 변경']]])->assertOk()->assertJson(['data' => ['added' => 1, 'total' => 2]]);
        $this->agent('POST', $url, $plain, ['evals' => [['예약 바꿀래요', '상담사']]])->assertUnprocessable();
        $this->agent('POST', $url, $plain, ['evals' => [['', '']]])->assertUnprocessable();
        $this->assertSame([['예약 바꿀래요', '예약 변경'], ['환불할래요', '환불 요청']], $bot->fresh()->evals);
    }

    public function test_run_evals_classifies_with_draft_examples_and_reports_wrong_ones(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $bot->forceFill([
            'intents' => [['name' => '환불 요청', 'desc' => '', 'examples' => [['text' => '환불하고 싶어요', 'trained' => false]], 'slots' => [], 'answer' => '']],
            'evals' => [['환불할래요', '환불 요청'], ['상담원 연결', '상담사'], ['날씨 어때', '근거 없음']],
        ])->save();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/internal/preview/classify' => Http::response(['results' => [
            ['text' => '환불할래요', 'kind' => 'intent', 'intent' => '환불 요청', 'label' => '인텐트 · 환불 요청'],
            ['text' => '상담원 연결', 'kind' => 'none', 'label' => '근거 없음'],
            ['text' => '날씨 어때', 'kind' => 'none', 'label' => '근거 없음'],
        ]])]);

        $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/evals/run", $plain)->assertOk()->assertJson(['data' => [
            'total' => 3, 'correct' => 2, 'rate' => 67, 'wrong' => [['q' => '상담원 연결', 'expect' => '상담사', 'got' => '근거 없음']],
        ]]);
        // 에이전트의 평가는 학습 전 예시까지 실어 보낸다
        Http::assertSent(fn (Request $request): bool => $request['snapshot']['intents'][0]['examples'] === ['환불하고 싶어요'] && $request['texts'] === ['환불할래요', '상담원 연결', '날씨 어때']);
    }

    public function test_agent_classify_uses_untrained_examples_but_the_admin_preview_does_not(): void
    {
        [$bot, $plain] = $this->botWithToken();
        $bot->forceFill(['intents' => [['name' => '환불 요청', 'desc' => '', 'examples' => [['text' => '환불하고 싶어요', 'trained' => false]], 'slots' => [], 'answer' => '']]])->save();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response(['results' => []])]);

        $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/preview/classify", $plain, ['texts' => ['환불']])->assertOk();
        Http::assertSent(fn (Request $request): bool => $request['snapshot']['intents'][0]['examples'] === ['환불하고 싶어요']);

        $this->actingAs((new User)->forceFill(['id' => 1, 'name' => '관리자', 'email' => 'a@example.test']));
        $this->postJson("/api/v1/bots/{$bot->id}/preview/classify", ['texts' => ['환불']])->assertOk();
        Http::assertSent(fn (Request $request): bool => $request['snapshot']['intents'][0]['examples'] === []);
    }

    public function test_flow_versions_draft_and_regressions_can_be_read_before_confirmation(): void
    {
        [$bot, $plain] = $this->botWithToken(confirmed: false);
        $base = "/api/v1/ai-agent/bots/{$bot->id}";
        $live = json_decode(json_encode(self::GRAPH));
        $draft = json_decode(json_encode(self::GRAPH));
        $draft->nodes[1]->cfg->text = '환불은 7일 안에 신청할 수 있어요.';
        $flow = Flow::factory()->published(2, $live)->create(['bot_id' => $bot->id, 'graph' => $draft]);
        FlowPublish::query()->create(['bot_id' => $bot->id, 'flow_key' => $flow->flow_key, 'flow_name' => $flow->name, 'version' => 1, 'memo' => '첫 판', 'graph' => null, 'published_at' => now()->subDay()]);
        FlowPublish::query()->create(['bot_id' => $bot->id, 'flow_key' => $flow->flow_key, 'flow_name' => $flow->name, 'version' => 2, 'memo' => '둘째 판', 'graph' => $live, 'published_at' => now()]);

        $this->agent('GET', "{$base}/flows/{$flow->flow_key}", $plain)->assertOk()
            ->assertJsonPath('data.graph.nodes.1.cfg.text', '환불은 7일 안에 신청할 수 있어요.')
            ->assertJsonPath('data.live.ver', 2);
        $this->agent('GET', "{$base}/flows/{$flow->flow_key}/versions", $plain)->assertOk()
            ->assertJsonPath('data.0.ver', 2)->assertJsonPath('data.0.live', true)->assertJsonPath('data.1.hasGraph', false);
        $this->agent('GET', "{$base}/flows/{$flow->flow_key}/versions/2", $plain)->assertOk()
            ->assertJsonPath('data.graph.nodes.1.cfg.text', '환불은 마이페이지에서 신청할 수 있어요.');
        $this->agent('GET', "{$base}/flows/{$flow->flow_key}/versions/9", $plain)->assertNotFound();
        // 판을 되돌리는 경로는 없다 — 초안을 덮어쓰는 일은 관리자가 판 비교 창에서 한다
        $this->agent('POST', "{$base}/flows/{$flow->flow_key}/versions/1/restore", $plain)->assertNotFound();

        RegressionTest::query()->create(['bot_id' => $bot->id, 'name' => '환불 대화', 'body' => (object) ['start' => new \stdClass, 'steps' => [['input' => null, 'expect' => ['say' => ['안녕하세요'], 'nodes' => []]]]]]);
        $other = Bot::factory()->create();
        RegressionTest::query()->create(['bot_id' => $other->id, 'name' => '남의 시험', 'body' => (object) ['start' => new \stdClass, 'steps' => []]]);
        $otherFlow = Flow::factory()->create(['bot_id' => $other->id]);
        $this->agent('GET', "{$base}/regressions", $plain)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', '환불 대화')
            ->assertJsonPath('data.0.steps.0.expect.say.0', '안녕하세요');
        $this->agent('GET', "{$base}/flows/{$otherFlow->flow_key}", $plain)->assertNotFound();
    }

    public function test_url_import_makes_a_draft_doc_of_this_run(): void
    {
        [$bot, $plain] = $this->botWithToken();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/internal/knowledge/import-url' => Http::response(['title' => '이용 안내', 'body' => "## 1쪽\n\n환불은 7일 안에", 'url' => 'https://example.com/guide.pdf', 'truncated' => false])]);
        $base = "/api/v1/ai-agent/bots/{$bot->id}";

        $doc = $this->agent('POST', "{$base}/knowledge/url", $plain, ['url' => 'https://example.com/guide.pdf'])->assertCreated()
            ->assertJsonPath('data.title', '이용 안내')->assertJsonPath('meta.truncated', false)->json('data');
        $row = KnowledgeDoc::query()->where('doc_key', $doc['id'])->firstOrFail();
        $this->assertSame(['url', 'https://example.com/guide.pdf', null], [$row->source_kind, $row->source_url, $row->live_version]);
        // 이 실행이 넣은 문서라 고칠 수 있다
        $this->agent('PUT', "{$base}/knowledge/{$doc['id']}", $plain, ['title' => '이용 안내', 'body' => '환불은 14일 안에'])->assertOk();
        $this->agent('POST', "{$base}/knowledge/url", $plain, ['url' => 'ftp://example.com/a'])->assertUnprocessable();
    }

    public function test_agent_preview_keeps_the_turn_path_for_regression_runs(): void
    {
        [$bot, $plain] = $this->botWithToken(confirmed: false);
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/internal/preview/sessions' => Http::response([
            'sessionId' => 'p_abc', 'messages' => [['index' => 0, 'type' => 'bot', 'text' => '안녕하세요']],
            'turn' => ['path' => [['node' => 'n1']]], 'debug' => ['trace' => ['x'], 'vars' => ['a' => 1], 'at' => 'n1', 'stack' => [], 'toolResults' => []],
        ])]);

        $this->agent('POST', "/api/v1/ai-agent/bots/{$bot->id}/preview/sessions", $plain, ['caller' => '01012345678'])->assertOk()
            ->assertJsonPath('data.turn.path.0.node', 'n1');
        Http::assertSent(fn (Request $request): bool => $request['caller'] === '01012345678');
    }
}
