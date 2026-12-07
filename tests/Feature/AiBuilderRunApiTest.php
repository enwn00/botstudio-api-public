<?php

namespace Tests\Feature;

use App\Models\AiAgentToken;
use App\Models\AiBuilderSetting;
use App\Models\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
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

    /** @param  array<string, mixed>  $run */
    private function runtime(array $run = []): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'test-internal-secret-0123456789', 'services.ai_agent.url' => 'http://api-web/api/v1/ai-agent']);
        Http::fake([
            'runtime.test/internal/ai-builder/status' => Http::response(['ollama' => ['on' => false, 'model' => 'qwen3:8b'], 'key' => ['received' => false, 'last4' => null]]),
            'runtime.test/internal/ai-builder/runs' => Http::response(['id' => self::RUN], 202),
            'runtime.test/internal/ai-builder/runs/'.self::RUN => Http::response($run),
            'runtime.test/internal/ai-builder/runs/'.self::RUN.'/stop' => Http::response(['stopping' => true]),
        ]);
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
}
