<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ConversationController;
use App\Models\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 대화 기록 — 대화 실행 서비스가 가진 대화를 관리자 화면에 넘기는 중계. */
class ConversationApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-for-tests-0123456789';

    private const SESSION = '0123456789abcdef0123456789abcdef';

    private function runtimeAnswers(array $body, int $status = 200): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response($body, $status)]);
    }

    public function test_the_list_is_read_from_the_runtime_with_the_internal_secret(): void
    {
        $bot = Bot::factory()->create();
        $summary = ['id' => self::SESSION, 'release' => 3, 'turns' => 2, 'firstText' => '취소 수수료 있어요?', 'path' => ['문서로 답함'], 'outcome' => 'doc'];
        $this->runtimeAnswers(['botId' => $bot->id, 'sessions' => [$summary]]);

        $response = $this->getJson("/api/v1/bots/{$bot->id}/conversations?limit=10");

        $response->assertOk()->assertJsonPath('data.sessions.0.firstText', '취소 수수료 있어요?')->assertJsonPath('data.sessions.0.outcome', 'doc');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === "http://runtime.test/internal/bots/{$bot->id}/sessions?limit=10"
            && $request->hasHeader('X-Internal-Secret', self::SECRET));
    }

    public function test_the_list_limit_is_kept_between_one_and_a_hundred(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'sessions' => []]);

        $this->getJson("/api/v1/bots/{$bot->id}/conversations?limit=5000")->assertOk();
        $this->getJson("/api/v1/bots/{$bot->id}/conversations")->assertOk();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'sessions?limit=100'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'sessions?limit=30'));
    }

    public function test_bot_stats_are_read_from_the_runtime_for_the_asked_range(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'from' => '2026-12-02', 'to' => '2026-12-08', 'totals' => ['sessions' => 3], 'flows' => []]);

        $response = $this->getJson("/api/v1/bots/{$bot->id}/stats?from=2026-12-02&to=2026-12-08");

        $response->assertOk()->assertJsonPath('data.totals.sessions', 3)->assertJsonPath('data.from', '2026-12-02');
        Http::assertSent(fn (Request $request): bool => $request->url() === "http://runtime.test/internal/bots/{$bot->id}/stats?from=2026-12-02&to=2026-12-08"
            && $request->hasHeader('X-Internal-Secret', self::SECRET));
    }

    public function test_bot_stats_pass_the_runtime_range_error_through(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['message' => '기간은 90일까지 고를 수 있어요.'], 422);

        $this->getJson("/api/v1/bots/{$bot->id}/stats?from=2026-01-01&to=2026-12-08")
            ->assertStatus(422)->assertJsonPath('message', '기간은 90일까지 고를 수 있어요.');
    }

    public function test_bot_stats_are_hidden_in_the_read_only_demo_and_need_the_runtime(): void
    {
        $bot = Bot::factory()->create();
        config(['demo.read_only' => true]);
        $this->getJson("/api/v1/bots/{$bot->id}/stats?from=2026-12-02&to=2026-12-08")->assertForbidden()->assertJsonPath('message', ConversationController::HIDDEN_IN_DEMO);

        config(['demo.read_only' => false, 'services.runtime.url' => null]);
        $this->getJson("/api/v1/bots/{$bot->id}/stats?from=2026-12-02&to=2026-12-08")->assertStatus(503);
    }

    public function test_stats_are_read_from_the_runtime_for_the_asked_days(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'days' => 14, 'total' => 3, 'byOutcome' => ['done' => 1, 'missed' => 2], 'missed' => [['text' => '오늘 점심 뭐 먹지?', 'count' => 2]], 'truncated' => false]);

        $response = $this->getJson("/api/v1/bots/{$bot->id}/conversations/stats?days=14");

        $response->assertOk()->assertJsonPath('data.total', 3)->assertJsonPath('data.missed.0.text', '오늘 점심 뭐 먹지?');
        Http::assertSent(fn (Request $request): bool => $request->url() === "http://runtime.test/internal/bots/{$bot->id}/sessions/stats?days=14");
    }

    public function test_stats_days_are_kept_between_one_and_ninety_and_default_to_a_week(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'days' => 7, 'total' => 0, 'byOutcome' => [], 'missed' => [], 'truncated' => false]);

        $this->getJson("/api/v1/bots/{$bot->id}/conversations/stats?days=9999")->assertOk();
        $this->getJson("/api/v1/bots/{$bot->id}/conversations/stats")->assertOk();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'stats?days=90'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'stats?days=7'));
    }

    public function test_stats_are_hidden_in_the_read_only_demo(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'missed' => [['text' => '다른 방문자의 말', 'count' => 1]]]);
        config(['demo.read_only' => true]);

        $this->getJson("/api/v1/bots/{$bot->id}/conversations/stats")->assertForbidden()->assertJsonPath('message', ConversationController::HIDDEN_IN_DEMO);

        Http::assertNothingSent();
    }

    public function test_one_conversation_is_read_with_its_messages_and_trace(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'summary' => ['id' => self::SESSION, 'outcome' => 'done'], 'messages' => [['index' => 0, 'type' => 'user', 'text' => '예약 변경할게요']], 'trace' => [['kind' => '흐름', 'text' => '「예약 변경」']]]);

        $response = $this->getJson("/api/v1/bots/{$bot->id}/conversations/".self::SESSION);

        $response->assertOk()->assertJsonPath('data.messages.0.text', '예약 변경할게요')->assertJsonPath('data.trace.0.kind', '흐름');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://runtime.test/internal/sessions/'.self::SESSION);
    }

    public function test_a_conversation_of_another_bot_is_not_shown(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => 'someone-else', 'summary' => [], 'messages' => [['index' => 0, 'type' => 'user', 'text' => '남의 대화']], 'trace' => []]);

        $response = $this->getJson("/api/v1/bots/{$bot->id}/conversations/".self::SESSION);

        $response->assertNotFound()->assertJsonPath('message', '대화를 찾을 수 없어요.');
        $this->assertStringNotContainsString('남의 대화', (string) $response->getContent());
    }

    public function test_a_malformed_conversation_id_is_not_sent_to_the_runtime(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers([]);

        $this->getJson("/api/v1/bots/{$bot->id}/conversations/not-a-session")->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_the_runtimes_refusal_is_passed_on_in_readable_words(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['message' => '대화를 찾을 수 없어요. 오래된 대화는 정리되어 지워졌을 수 있습니다.'], 404);

        $this->getJson("/api/v1/bots/{$bot->id}/conversations/".self::SESSION)
            ->assertNotFound()
            ->assertJsonPath('message', '대화를 찾을 수 없어요. 오래된 대화는 정리되어 지워졌을 수 있습니다.');
    }

    public function test_it_says_so_when_the_runtime_does_not_answer(): void
    {
        $bot = Bot::factory()->create();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->getJson("/api/v1/bots/{$bot->id}/conversations")
            ->assertStatus(503)
            ->assertJsonPath('message', '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.');
    }

    public function test_conversations_are_hidden_in_the_read_only_demo(): void
    {
        $bot = Bot::factory()->create();
        $this->runtimeAnswers(['botId' => $bot->id, 'sessions' => [['id' => self::SESSION, 'firstText' => '다른 방문자의 말']]]);
        config(['demo.read_only' => true]);

        $list = $this->getJson("/api/v1/bots/{$bot->id}/conversations");
        $one = $this->getJson("/api/v1/bots/{$bot->id}/conversations/".self::SESSION);

        $list->assertForbidden()->assertJsonPath('message', ConversationController::HIDDEN_IN_DEMO);
        $one->assertForbidden();
        Http::assertNothingSent();
    }
}
