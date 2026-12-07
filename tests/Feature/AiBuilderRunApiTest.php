<?php

namespace Tests\Feature;

use App\Models\AiAgentToken;
use App\Models\AiBuilderSetting;
use App\Models\Bot;
use App\Models\KnowledgeDoc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AI 봇 만들기 실행 시작 — 실행 하나에만 쓰는 토큰을 발급해 대화 실행 서비스에 맡긴다. 키는 Claude 모드일 때만 머리로 넘긴다.
 */
class AiBuilderRunApiTest extends TestCase
{
    use RefreshDatabase;

    private const RUN = '0123456789abcdef0123456789abcdef';

    /** 시험용 예시 키(실제 키가 아니다) */
    private const KEY = 'sk-ant-example-0000000000000000000000-wxyz';

    /**
     * @param  array<string, mixed>  $run
     * @param  array{0: int, 1: array<string, mixed>}  $continue
     */
    private function runtime(array $run = [], array $continue = [202, ['status' => 'running', 'phase' => 'building']], bool $ollamaOn = false): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'test-internal-secret-0123456789', 'services.ai_agent.url' => 'http://api-web/api/v1/ai-agent']);
        Http::fake([
            'runtime.test/internal/ai-builder/status' => Http::response(['ollama' => ['on' => $ollamaOn, 'model' => 'qwen3:8b'], 'key' => ['received' => false, 'last4' => null]]),
            'runtime.test/internal/ai-builder/runs' => Http::response(['id' => self::RUN], 202),
            'runtime.test/internal/ai-builder/runs/'.self::RUN.'/stop' => Http::response(['stopping' => true]),
            'runtime.test/internal/ai-builder/runs/'.self::RUN.'/continue' => Http::response($continue[1], $continue[0]),
            'runtime.test/internal/ai-builder/runs/'.self::RUN.'*' => Http::response($run + ['limits' => ['maxTokensPerCall' => 16000, 'maxToolRounds' => 40, 'maxTotalTokens' => 300000]]),
            'runtime.test/internal/ai-builder/bots/*' => Http::response(['runs' => [['id' => self::RUN, 'status' => 'waiting', 'waitingFor' => 'confirm', 'prompt' => '환불 봇']]]),
        ]);
    }

    /** 실행을 하나 시작해 둔다 */
    private function started(Bot $bot): AiAgentToken
    {
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇'])->assertStatus(202);

        return AiAgentToken::query()->sole();
    }

    /** @return array<string, mixed> */
    private function waitingRun(Bot $bot, string $phase = 'planning'): array
    {
        return ['id' => self::RUN, 'botId' => $bot->id, 'mode' => 'mock', 'status' => 'waiting', 'phase' => $phase, 'waitingFor' => $phase === 'planning' ? 'confirm' : 'reply', 'plan' => ['summary' => '환불 봇', 'items' => []]];
    }

    public function test_starting_a_run_issues_a_token_for_this_bot_and_hands_it_to_the_runtime_without_a_key_in_mock_mode(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime();

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 문의 받는 봇'])
            ->assertStatus(202)->assertJson(['data' => ['id' => self::RUN, 'mode' => 'mock']]);

        $token = AiAgentToken::query()->sole();
        $this->assertSame([$bot->id, self::RUN], [$token->bot_id, $token->run_id]);
        Http::assertSent(function (Request $request) use ($bot, $token): bool {
            if (! str_ends_with($request->url(), '/internal/ai-builder/runs')) {
                return false;
            }
            $plain = $request['agent']['token'];

            return $request['botId'] === $bot->id && $request['mode'] === 'mock' && $request['prompt'] === '환불 문의 받는 봇'
                && $request['agent']['url'] === 'http://api-web/api/v1/ai-agent'
                && hash('sha256', $plain) === $token->token_hash && ! $request->hasHeader('X-AI-Key');
        });
    }

    public function test_claude_mode_sends_the_key_only_in_the_header(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime();
        AiBuilderSetting::current()->forceFill(['anthropic_key' => self::KEY, 'key_last4' => 'wxyz'])->save();

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇'])->assertStatus(202)->assertJsonPath('data.mode', 'claude');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/internal/ai-builder/runs')
            && $request->header('X-AI-Key') === [self::KEY] && ! str_contains($request->body(), self::KEY));
    }

    public function test_ollama_mode_runs_on_the_runtime_without_a_key(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime(ollamaOn: true);
        AiBuilderSetting::current()->forceFill(['mode' => 'ollama', 'anthropic_key' => self::KEY, 'key_last4' => 'wxyz'])->save();

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇'])->assertStatus(202)
            ->assertJson(['data' => ['mode' => 'ollama', 'modeLabel' => 'Ollama(이 컴퓨터)']]);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/internal/ai-builder/runs')
            && $request['mode'] === 'ollama' && ! $request->hasHeader('X-AI-Key') && ! str_contains($request->body(), self::KEY));
    }

    public function test_a_failed_start_revokes_the_token(): void
    {
        $bot = Bot::factory()->create();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'x']);
        Http::fake([
            'runtime.test/internal/ai-builder/status' => Http::response(['ollama' => ['on' => false]]),
            'runtime.test/internal/ai-builder/runs' => Http::response(['message' => '이 봇에서 이미 AI 봇 만들기가 돌고 있습니다.'], 409),
        ]);

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇'])->assertStatus(409)->assertJson(['message' => '이 봇에서 이미 AI 봇 만들기가 돌고 있습니다.']);
        $this->assertNotNull(AiAgentToken::query()->sole()->revoked_at);
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => ''])->assertUnprocessable();
    }

    public function test_reading_an_ended_run_revokes_its_token_and_other_bots_cannot_read_it(): void
    {
        $bot = Bot::factory()->create();
        $other = Bot::factory()->create();
        $this->runtime(['id' => self::RUN, 'botId' => $bot->id, 'status' => 'ended', 'stop' => ['reason' => 'done']]);
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇'])->assertStatus(202);

        $this->getJson("/api/v1/bots/{$other->id}/ai-builder/runs/".self::RUN)->assertNotFound();
        $this->getJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN)->assertOk()->assertJsonPath('data.stop.reason', 'done');
        $this->assertNotNull(AiAgentToken::query()->sole()->revoked_at);
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'/stop')->assertOk()->assertJsonPath('data.stopping', true);
        $this->postJson("/api/v1/bots/{$other->id}/ai-builder/runs/".self::RUN.'/stop')->assertNotFound();
        $this->getJson("/api/v1/bots/{$bot->id}/ai-builder/runs/nope")->assertNotFound();
    }

    public function test_start_hands_over_material_documents_of_this_bot_only_by_key_and_title(): void
    {
        $bot = Bot::factory()->create();
        $other = Bot::factory()->create();
        KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'k1', 'title' => '배송 안내', 'body' => '이틀 안에 보냅니다.', 'position' => 0]);
        KnowledgeDoc::query()->create(['bot_id' => $other->id, 'doc_key' => 'k2', 'title' => '남의 문서', 'body' => '비밀', 'position' => 0]);
        $this->runtime();

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇', 'materials' => ['k2']])->assertUnprocessable();
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇', 'materials' => array_fill(0, 11, 'k1')])->assertUnprocessable();
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs", ['prompt' => '환불 봇', 'materials' => ['k1']])
            ->assertStatus(202)->assertJsonPath('data.limits.maxTotalTokens', 300000);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/internal/ai-builder/runs')
            && $request['materials'] === [['docKey' => 'k1', 'title' => '배송 안내']] && ! str_contains($request->body(), '이틀 안에'));
    }

    public function test_confirming_marks_the_token_rotates_it_and_asks_the_runtime_to_build(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime($this->waitingRun($bot));
        $token = $this->started($bot);
        $firstHash = $token->token_hash;
        $this->assertNull($token->confirmed_at);

        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'/confirm')->assertStatus(202)->assertJsonPath('data.phase', 'building');
        $token->refresh();
        $this->assertNotNull($token->confirmed_at);
        $this->assertNotSame($firstHash, $token->token_hash);
        $this->assertNull($token->revoked_at);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/continue') && $request['kind'] === 'confirm'
            && hash('sha256', $request['agent']['token']) === $token->token_hash);
    }

    public function test_confirm_is_refused_unless_a_plan_is_waiting(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime(['id' => self::RUN, 'botId' => $bot->id, 'mode' => 'mock', 'status' => 'running', 'phase' => 'planning', 'plan' => null]);
        $this->started($bot);
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'/confirm')->assertStatus(409);
        $this->assertNull(AiAgentToken::query()->sole()->confirmed_at);
        $other = Bot::factory()->create();
        $this->postJson("/api/v1/bots/{$other->id}/ai-builder/runs/".self::RUN.'/confirm')->assertNotFound(); // 다른 봇의 실행
    }

    public function test_a_refused_continue_undoes_the_confirmation_and_revokes_the_token(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime($this->waitingRun($bot), [409, ['message' => '기다리는 실행이 아닙니다(끝났거나 없습니다).']]);
        $token = $this->started($bot);
        $this->postJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'/confirm')->assertStatus(409)->assertJsonPath('message', '기다리는 실행이 아닙니다(끝났거나 없습니다).');
        $token->refresh();
        $this->assertNull($token->confirmed_at);
        $this->assertNotNull($token->revoked_at);
    }

    public function test_a_message_revises_or_continues_with_materials_and_needs_text(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::query()->create(['bot_id' => $bot->id, 'doc_key' => 'k1', 'title' => '배송 안내', 'body' => '이틀', 'position' => 0]);
        $this->runtime($this->waitingRun($bot, 'building'), [202, ['status' => 'running', 'phase' => 'building']]);
        $this->started($bot);

        $url = "/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'/messages';
        $this->postJson($url, ['text' => ''])->assertUnprocessable();
        $this->postJson($url, ['text' => '배송 문의도 넣어 줘', 'materials' => ['nope']])->assertUnprocessable();
        $this->postJson($url, ['text' => '배송 문의도 넣어 줘', 'materials' => ['k1']])->assertStatus(202);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/continue') && $request['kind'] === 'message'
            && $request['text'] === '배송 문의도 넣어 줘' && $request['materials'] === [['docKey' => 'k1', 'title' => '배송 안내']]);
        $this->assertNull(AiAgentToken::query()->sole()->confirmed_at, '말은 확인 표시를 남기지 않는다');
    }

    public function test_progress_is_read_after_a_sequence_and_a_waiting_run_gives_up_its_token(): void
    {
        $bot = Bot::factory()->create();
        $this->runtime($this->waitingRun($bot) + ['events' => [], 'lastSeq' => 4]);
        $this->started($bot);

        $this->getJson("/api/v1/bots/{$bot->id}/ai-builder/runs/".self::RUN.'?after=3')->assertOk()->assertJsonPath('data.waitingFor', 'confirm');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/internal/ai-builder/runs/'.self::RUN.'?after=3'));
        $this->assertNotNull(AiAgentToken::query()->sole()->revoked_at);

        $this->getJson("/api/v1/bots/{$bot->id}/ai-builder/runs")->assertOk()->assertJsonPath('data.0.waitingFor', 'confirm');
    }

    public function test_materials_become_draft_knowledge_documents_from_text_or_a_file(): void
    {
        $bot = Bot::factory()->create();
        $url = "/api/v1/bots/{$bot->id}/ai-builder/materials";

        $text = $this->postJson($url, ['type' => 'text', 'title' => '환불 규정', 'body' => '7일 안에 신청합니다.'])
            ->assertCreated()->assertJsonPath('data.source', 'text')->assertJsonPath('data.title', '환불 규정');
        $file = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('shipping.md', "# 배송 안내\n\n이틀 안에 보냅니다.")], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.source', 'file')->assertJsonPath('data.title', '배송 안내');
        $this->postJson($url, ['type' => 'pdf'])->assertUnprocessable();
        $this->postJson($url, ['type' => 'text', 'title' => '', 'body' => 'x'])->assertUnprocessable();

        $docs = KnowledgeDoc::query()->where('bot_id', $bot->id)->get();
        $this->assertEqualsCanonicalizing([$text->json('data.docKey'), $file->json('data.docKey')], $docs->pluck('doc_key')->all());
        $this->assertTrue($docs->every(fn (KnowledgeDoc $doc): bool => $doc->live_version === null), '자료는 초안이다');
    }
}
