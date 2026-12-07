<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Support\ReleaseSnapshot;
use App\Support\ToolSecret;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 등록 API 도구의 요청 헤더(시연 요청 15) — 값은 잠가서 저장하고, 관리자 응답에는 이름과 「값 있음」만, 비워 보내면 저장된 값을 이어 쓴다.
 */
class ToolHeadersApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 시험이 환경(.env)의 INTERNAL_SECRET 에 기대지 않게 — 예시 값
        config(['services.runtime.secret' => 'example-internal-secret-0123456789']);
    }

    /** @return array<string, mixed> */
    private function tool(array $headers): array
    {
        return [
            'id' => 'order_find', 'name' => '주문 찾기', 'desc' => '', 'method' => 'GET',
            'url' => 'http://host.docker.internal:8411/orders?no={주문번호}',
            'inputs' => [['label' => '주문번호', 'req' => true]],
            'outputs' => [['key' => 'order_state', 'label' => '상태', 'type' => 'text', 'path' => 'state']],
            'headers' => $headers,
        ];
    }

    public function test_header_value_is_sealed_hidden_from_admin_and_kept_when_sent_empty(): void
    {
        $bot = Bot::factory()->create();
        // 예시 값 — 실제 키가 아니다
        $res = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool([['name' => 'X-Api-Key', 'value' => 'example-key-123']])]]]);
        $res->assertOk()->assertJsonPath('data.settings.tools.0.headers', [['name' => 'X-Api-Key', 'set' => true]]);
        $this->assertStringNotContainsString('example-key-123', $res->getContent());
        $this->assertStringNotContainsString(ToolSecret::PREFIX, $res->getContent(), '잠근 값도 관리자에게 보내지 않는다');

        $stored = $bot->fresh()->settings['tools'][0]['headers'][0];
        $this->assertSame('X-Api-Key', $stored['name']);
        $this->assertArrayNotHasKey('value', $stored);
        $this->assertSame('example-key-123', ToolSecret::open($stored['secret']));
        $this->assertStringNotContainsString('example-key-123', json_encode($bot->fresh()->settings));

        // 화면이 받은 모양 그대로(값 없이) 다시 저장하면 저장된 값을 이어 쓴다 — 관리자가 보낸 secret 은 쓰지 않는다
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool([['name' => 'X-Api-Key', 'set' => true, 'secret' => 'v1.forged']])]]])->assertOk();
        $this->assertSame($stored['secret'], $bot->fresh()->settings['tools'][0]['headers'][0]['secret']);

        // 릴리스에는 잠근 값이 간다(실행 서비스가 푼다)
        $this->assertSame($stored['secret'], ReleaseSnapshot::content($bot->fresh())['tools'][0]['headers'][0]['secret']);
    }

    public function test_new_header_without_value_and_bad_headers_are_refused(): void
    {
        $bot = Bot::factory()->create();
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool([['name' => 'X-Api-Key']])]]])
            ->assertStatus(422)->assertJsonFragment(['API 도구 1번(「주문 찾기」)의 헤더 「X-Api-Key」에 값을 넣어 주세요.']);
        foreach ([['name' => 'Host', 'value' => 'x'], ['name' => '키 이름', 'value' => 'x'], ['name' => 'X-A', 'value' => "a\r\nb"]] as $bad) {
            $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool([$bad])]]])->assertStatus(422);
        }
        $six = array_map(fn (int $i): array => ['name' => "X-H{$i}", 'value' => 'v'], range(1, 6));
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool($six)]]])->assertStatus(422);
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['tools' => [$this->tool([['name' => 'X-A', 'value' => '1'], ['name' => 'x-a', 'value' => '2']])]]])->assertStatus(422);
    }

    public function test_seal_round_trip_and_wrong_input_opens_to_null(): void
    {
        $sealed = ToolSecret::seal('example');
        $this->assertSame('example', ToolSecret::open($sealed));
        $this->assertNotSame($sealed, ToolSecret::seal('example'), '같은 값도 잠글 때마다 다르다');
        foreach (['', 'v1.', 'v1.abc', 'v2.'.substr($sealed, 3), substr($sealed, 0, -2).'AA'] as $bad) {
            $this->assertNull(ToolSecret::open($bad), $bad);
        }
    }
}
