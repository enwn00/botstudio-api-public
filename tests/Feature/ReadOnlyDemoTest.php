<?php

namespace Tests\Feature;

use App\Http\Middleware\BlockWritesInReadOnlyDemo;
use App\Models\Bot;
use App\Models\Flow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 읽기 전용 데모 — 보기와 미리보기는 되고, 바꾸는 요청은 서버가 거절하는지 본다.
 */
class ReadOnlyDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_demo_refuses_every_request_that_changes_data(): void
    {
        $flow = Flow::factory()->create(['name' => '예약 변경']);
        $bot = $flow->bot;
        config(['demo.read_only' => true]);
        $base = "/api/v1/bots/{$bot->id}";

        $responses = [
            '저장' => $this->putJson("{$base}/flows/{$flow->flow_key}", ['name' => '바꾼 이름']),
            '공개' => $this->postJson("{$base}/flows/{$flow->flow_key}/publish", ['memo' => '공개']),
            '삭제' => $this->deleteJson("{$base}/flows/{$flow->flow_key}"),
            '새 시나리오' => $this->postJson("{$base}/flows", ['id' => 'f_new', 'name' => '새 시나리오']),
            '봇 설정' => $this->patchJson($base, ['name' => '바꾼 봇']),
            '학습' => $this->postJson("{$base}/train"),
            '새 봇' => $this->postJson('/api/v1/bots', ['name' => '새 봇']),
            '되돌리기' => $this->postJson('/api/v1/demo/reset'),
        ];

        foreach ($responses as $what => $response) {
            $this->assertSame(403, $response->status(), $what);
            $this->assertSame(BlockWritesInReadOnlyDemo::MESSAGE, $response->json('message'), $what);
        }
        $this->assertSame('예약 변경', $flow->fresh()->name);
        $this->assertNull($flow->fresh()->live_version);
        $this->assertSame(1, Bot::query()->count());
        $this->assertSame(1, Flow::query()->count());
    }

    public function test_read_only_demo_still_serves_reads_and_says_it_is_read_only(): void
    {
        Flow::factory()->create();
        config(['demo.read_only' => true]);

        $this->getJson('/api/v1/bots')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.readOnly', true)->assertJsonPath('data.resettable', false);
    }

    public function test_read_only_demo_does_not_refuse_preview_requests(): void
    {
        $bot = Bot::factory()->create();
        config(['demo.read_only' => true, 'services.runtime.url' => 'http://runtime.test']);
        Http::fake(['runtime.test/*' => Http::response(['results' => []])]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/preview/classify", ['flows' => [], 'texts' => ['안녕하세요']]);

        $this->assertNotSame(403, $response->status());
    }

    public function test_read_only_demo_does_not_let_visitors_make_the_server_fetch_addresses_they_chose(): void
    {
        $bot = Bot::factory()->create();
        config(['demo.read_only' => true, 'services.runtime.url' => 'http://runtime.test']);
        Http::fake(['runtime.test/*' => Http::response(['sessionId' => 'p'.str_repeat('0', 32), 'messages' => []], 201)]);
        $base = "/api/v1/bots/{$bot->id}/preview";

        $node = ['type' => 'list', 'cfg' => ['from' => 'manual', 'html' => '<img src="{img}">', 'rows' => [['img' => 'https://attacker.example.test/x.png']]]];
        foreach (['노드 미리보기' => $this->postJson("{$base}/node", ['node' => $node]), '도구 시험 호출' => $this->postJson("{$base}/tool", ['tool' => 'shop_search'])] as $what => $response) {
            $this->assertSame(403, $response->status(), $what);
            $this->assertSame(BlockWritesInReadOnlyDemo::NO_FETCH, $response->json('message'), $what);
        }
        Http::assertNothingSent();

        // 테스트 대화는 되지만, 바깥 가져오기를 끈 채로 넘긴다(웹 콘텐츠를 가져오지 않고 이미지 주소도 서명하지 않는다)
        $this->postJson("{$base}/sessions", ['flows' => []])->assertCreated();
        Http::assertSent(fn ($request): bool => $request->url() === 'http://runtime.test/internal/preview/sessions' && $request['fetch'] === false);

        // API 선택지 시험 호출도 되지만 바깥 가져오기를 끈 채로 넘긴다(예시 API 도구의 흉내 응답만)
        $field = ['key' => 'region', 'type' => 'select', 'source' => ['tool' => 'sample_regions', 'list' => 'regions', 'value' => 'code']];
        $this->assertNotSame(403, $this->postJson("{$base}/options", ['field' => $field])->status());
        Http::assertSent(fn ($request): bool => $request->url() === 'http://runtime.test/internal/preview/options' && $request['fetch'] === false);

        // 주소 찾기 시험 호출도 같다
        $home = ['key' => 'home', 'type' => 'address', 'search' => ['tool' => 'sample_address', 'input' => '검색어', 'list' => 'results', 'road' => 'road']];
        $this->assertNotSame(403, $this->postJson("{$base}/address", ['field' => $home, 'query' => '누리'])->status());
        Http::assertSent(fn ($request): bool => $request->url() === 'http://runtime.test/internal/preview/address' && $request['fetch'] === false);
    }

    public function test_read_only_demo_limits_requests_per_visitor(): void
    {
        Bot::factory()->create();
        config(['demo.read_only' => true, 'demo.rate_limit_per_minute' => 3]);
        $from = fn (string $address): array => ['X-Forwarded-For' => "10.0.0.1, {$address}"];

        foreach (range(1, 3) as $_) {
            $this->getJson('/api/v1/bots', $from('203.0.113.7'))->assertOk();
        }
        $fourth = $this->getJson('/api/v1/bots', $from('203.0.113.7'));
        $someoneElse = $this->getJson('/api/v1/bots', $from('203.0.113.8'));

        $fourth->assertStatus(429)->assertJsonPath('message', BlockWritesInReadOnlyDemo::TOO_MANY)->assertHeader('Retry-After');
        $someoneElse->assertOk();
    }

    public function test_requests_are_not_limited_while_read_only_demo_is_off(): void
    {
        Bot::factory()->create();
        config(['demo.rate_limit_per_minute' => 1]);

        $this->getJson('/api/v1/bots')->assertOk();
        $this->getJson('/api/v1/bots')->assertOk();
    }

    public function test_writes_work_while_read_only_demo_is_off(): void
    {
        $flow = Flow::factory()->create(['name' => '예약 변경']);

        $response = $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}", ['name' => '바꾼 이름']);

        $response->assertOk();
        $this->assertSame('바꾼 이름', $flow->fresh()->name);
        $this->getJson('/api/v1/health')->assertJsonPath('data.readOnly', false);
    }
}
