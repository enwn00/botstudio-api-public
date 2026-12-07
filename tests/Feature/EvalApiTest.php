<?php

namespace Tests\Feature;

use App\Models\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 평가 세트 실행 API(관리자) — 화면의 [평가 실행]과 같은 계산을 서버에서 한다 */
class EvalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_eval_run_uses_trained_examples_only(): void
    {
        $bot = Bot::factory()->create();
        $bot->forceFill(['evals' => [['예약 바꿀래요', '예약 변경']]])->save();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'x']);
        Http::fake(['runtime.test/internal/preview/classify' => Http::response(['results' => [['text' => '예약 바꿀래요', 'kind' => 'intent', 'intent' => '예약 변경', 'label' => '인텐트 · 예약 변경']]])]);

        $this->postJson("/api/v1/bots/{$bot->id}/evals/run")->assertOk()->assertJson(['data' => ['total' => 1, 'correct' => 1, 'rate' => 100, 'wrong' => []]]);
        Http::assertSent(fn (Request $request): bool => $request['snapshot']['intents'][0]['examples'] === ['예약 변경할게요']);
    }

    public function test_eval_run_without_evals_or_runtime(): void
    {
        $bot = Bot::factory()->create();
        $this->postJson("/api/v1/bots/{$bot->id}/evals/run")->assertOk()->assertJson(['data' => ['total' => 0, 'rate' => null]]);
        $bot->forceFill(['evals' => [['예약 바꿀래요', '예약 변경']]])->save();
        config(['services.runtime.url' => '']);
        $this->postJson("/api/v1/bots/{$bot->id}/evals/run")->assertStatus(503);
    }
}
