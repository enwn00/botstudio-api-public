<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 처음 데이터로 되돌리기 — 예시 봇만 지우고 다시 넣는다. 새로 만든 봇 · 다른 작업의 봇은 남는다.
 */
class DemoResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        // 환경을 local 로 바꾸면 테스트용 요청 위조 검사 면제도 풀린다 — 화면처럼 같은 출처에서 보낸 요청으로 부른다
        $this->app['env'] = 'local';
        $this->withHeader('Sec-Fetch-Site', 'same-origin');
        $this->seed(PrototypeSeeder::class);
    }

    public function test_the_plan_lists_the_example_bots_and_the_bots_that_stay(): void
    {
        Bot::findOrFail('b1')->update(['name' => '고친 이름']);
        $other = Flow::factory()->create()->bot;

        $this->getJson('/api/v1/demo/reset')
            ->assertOk()
            ->assertJsonPath('data.examples.0', ['id' => 'b1', 'name' => '공유오피스 고객센터', 'now' => '고친 이름'])
            ->assertJsonPath('data.examples.1.id', 'b2')
            ->assertJsonPath('data.kept', [['id' => $other->id, 'name' => $other->name]]);
    }

    public function test_reset_puts_back_only_the_example_bots(): void
    {
        Bot::findOrFail('b1')->update(['name' => '고친 이름']);
        Flow::where('bot_id', 'b1')->where('flow_key', 'f_booking')->update(['name' => '회의실 예약(고침)']);
        Bot::findOrFail('b2')->delete();
        $kept = Flow::factory()->create();

        $this->postJson('/api/v1/demo/reset')->assertOk()->assertJsonPath('data.reset', ['b1', 'b2'])->assertJsonPath('data.kept', 1);

        $this->assertSame('공유오피스 고객센터', Bot::findOrFail('b1')->name);
        $this->assertSame('회의실 예약', Flow::where('bot_id', 'b1')->where('flow_key', 'f_booking')->value('name'));
        $this->assertTrue(Bot::whereKey('b2')->exists(), '지운 예시 봇도 다시 넣는다');
        $this->assertTrue(Flow::whereKey($kept->id)->exists(), '다른 봇과 그 시나리오는 그대로');
    }

    public function test_it_is_only_for_local(): void
    {
        $this->app['env'] = 'production';
        $this->getJson('/api/v1/demo/reset')->assertForbidden();
        $this->postJson('/api/v1/demo/reset')->assertForbidden();
    }
}
