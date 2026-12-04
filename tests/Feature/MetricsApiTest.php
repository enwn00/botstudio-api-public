<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\MetricsController;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 대화 턴 지표 — 대화 실행 서비스의 /internal/metrics 를 관리자에게 넘기는 중계(3-9). */
class MetricsApiTest extends TestCase
{
    private const SECRET = 'secret-for-tests-0123456789';

    /** runtime 이 실제로 주는 모양(창 · 누적 · 나누기별 · 단계별)을 줄인 것 */
    private const METRICS = [
        'window' => ['turns' => 4, 'p50' => 7, 'p95' => 13116, 'errorRate' => 0],
        'total' => ['turns' => 9, 'errors' => 0],
        'byRoute' => ['doc' => ['turns' => 2, 'p50' => 12943, 'p95' => 13116]],
        'byStage' => ['answer' => ['turns' => 2, 'p50' => 13032, 'p95' => 13032], 'model_load' => ['turns' => 3, 'p50' => 5174, 'p95' => 5505]],
    ];

    private function runtimeAt(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
    }

    public function test_metrics_need_an_admin_login(): void
    {
        Auth::logout();
        $this->runtimeAt();
        Http::fake(['runtime.test/*' => Http::response(self::METRICS)]);

        $this->getJson('/api/v1/metrics')->assertUnauthorized()->assertJsonPath('message', '로그인이 필요합니다.');

        Http::assertNothingSent();
    }

    public function test_metrics_are_read_from_the_runtime_with_the_internal_secret_and_passed_on_as_they_are(): void
    {
        $this->runtimeAt();
        Http::fake(['runtime.test/*' => Http::response(self::METRICS)]);

        $response = $this->getJson('/api/v1/metrics');

        $response->assertOk()->assertExactJson(['data' => self::METRICS]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://runtime.test/internal/metrics'
            && $request->hasHeader('X-Internal-Secret', self::SECRET));
    }

    public function test_it_answers_503_with_a_short_message_when_the_runtime_is_down(): void
    {
        $this->runtimeAt();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->getJson('/api/v1/metrics')->assertStatus(503)->assertJsonPath('message', MetricsController::RUNTIME_DOWN);
    }

    public function test_it_answers_503_when_the_runtime_address_is_not_set(): void
    {
        config(['services.runtime.url' => '']);
        Http::fake();

        $this->getJson('/api/v1/metrics')->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_a_wrong_internal_secret_is_told_apart_from_a_runtime_error(): void
    {
        $this->runtimeAt();
        Http::fake(['runtime.test/*' => Http::sequence()->push(['message' => 'unauthorized'], 401)->push(['message' => 'boom'], 500)]);

        $this->getJson('/api/v1/metrics')->assertStatus(502)->assertJsonPath('message', '설계 서비스와 대화 실행 서비스의 내부 비밀(INTERNAL_SECRET)이 맞지 않습니다.');
        $this->getJson('/api/v1/metrics')->assertStatus(502)->assertJsonPath('message', '대화 실행 서비스가 지표를 주지 않았습니다(500).');
    }

    public function test_metrics_are_hidden_in_the_read_only_demo(): void
    {
        Auth::logout();
        $this->runtimeAt();
        Http::fake(['runtime.test/*' => Http::response(self::METRICS)]);
        config(['demo.read_only' => true]);

        $this->getJson('/api/v1/metrics')->assertForbidden()->assertJsonPath('message', MetricsController::HIDDEN_IN_DEMO);

        Http::assertNothingSent();
    }
}
