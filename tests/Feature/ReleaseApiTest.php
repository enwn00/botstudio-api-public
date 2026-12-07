<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Support\ReleasePublisher;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReleaseApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-for-tests-0123456789';

    /** 대화 실행 서비스가 받는 것으로 꾸민다. */
    private function runtimeAccepts(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response(['serving' => true])]);
    }

    private function runtimeIsDown(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
    }

    public function test_publishing_a_scenario_creates_a_release_and_sends_it_to_the_runtime(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);

        $response = $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/f_change/publish", ['memo' => '첫 공개']);

        $response->assertOk();
        $release = BotRelease::query()->where('bot_id', $flow->bot_id)->sole();
        $this->assertSame(1, $release->number);
        $this->assertSame('flow_published', $release->reason);
        $this->assertNotNull($release->delivered_at);
        Http::assertSent(function (Request $request) use ($flow): bool {
            $body = json_decode($request->body(), true);

            return $request->method() === 'PUT'
                && $request->url() === "http://runtime.test/internal/bots/{$flow->bot_id}/releases/1"
                && $request->hasHeader('X-Internal-Secret', self::SECRET)
                && $body['botId'] === $flow->bot_id && $body['release'] === 1
                && $body['flows'][0]['id'] === 'f_change' && $body['flows'][0]['ver'] === 1;
        });
    }

    public function test_saving_a_draft_does_not_create_a_release(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create();
        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['memo' => '공개']);

        $response = $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}", ['graph' => FlowFactory::startOnlyGraph('고치는 중')]);

        $response->assertOk();
        $this->assertSame(1, BotRelease::query()->count());
        Http::assertSentCount(1);
    }

    public function test_turning_off_a_published_scenario_creates_a_release_without_it(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create();
        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['memo' => '공개']);

        $response = $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}", ['active' => false]);

        $response->assertOk();
        $latest = BotRelease::query()->orderByDesc('number')->firstOrFail();
        $this->assertSame(2, $latest->number);
        $this->assertSame([], $latest->snapshot->flows);
    }

    public function test_training_creates_a_release_that_carries_the_newly_trained_example(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create(['intents' => [[
            'name' => '예약 변경', 'desc' => '', 'slots' => [], 'answer' => '',
            'examples' => [['text' => '예약 변경할게요', 'trained' => true], ['text' => '예약 날짜 옮기고 싶어요', 'trained' => false]],
        ]]]);
        app(ReleasePublisher::class)->sync($bot, 'before');

        $response = $this->postJson("/api/v1/bots/{$bot->id}/train");

        $response->assertOk();
        $releases = BotRelease::query()->where('bot_id', $bot->id)->orderBy('number')->get();
        $this->assertSame(['예약 변경할게요'], $releases[0]->snapshot->intents[0]->examples);
        $this->assertSame(['예약 변경할게요', '예약 날짜 옮기고 싶어요'], $releases[1]->snapshot->intents[0]->examples);
        $this->assertSame('trained', $releases[1]->reason);
    }

    public function test_saving_the_skin_creates_a_release_with_the_new_color(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => '#2B5FD9']]]);

        $response->assertOk();
        $release = BotRelease::query()->where('bot_id', $bot->id)->sole();
        $this->assertSame('settings_saved', $release->reason);
        $this->assertSame('#2B5FD9', $release->snapshot->skin->brand);
    }

    public function test_snapshot_leaves_out_drafts_and_unpublished_scenarios(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->published(3, FlowFactory::startOnlyGraph('운영 중인 인텐트'))->create(['flow_key' => 'f_live', 'graph' => FlowFactory::startOnlyGraph('고치는 중인 인텐트')]);
        Flow::factory()->for($bot)->create(['flow_key' => 'f_draft']);
        Flow::factory()->for($bot)->module()->published()->create(['flow_key' => 'f_module', 'active' => false]);

        $release = app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertSame(['f_live', 'f_module'], array_column($release->snapshot->flows, 'id'));
        $this->assertSame('운영 중인 인텐트', $release->snapshot->flows[0]->graph->nodes[0]->cfg->intent);
        $this->assertStringNotContainsString('고치는 중인 인텐트', json_encode($release->snapshot, JSON_UNESCAPED_UNICODE));
    }

    public function test_snapshot_has_only_what_the_runtime_needs(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create(['evals' => [['예약 바꾸고 싶어요', '예약 변경']], 'contexts' => [['name' => 'member_no', 'desc' => '회원번호', 'group' => '회원']]]);

        $release = app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertSame(
            ['botId', 'release', 'createdAt', 'botCreatedAt', 'reason', 'name', 'channels', 'skin', 'intro', 'tools', 'nlu', 'intents', 'entities', 'flows', 'knowledge'],
            array_keys((array) $release->snapshot),
        );
    }

    public function test_admin_save_succeeds_while_the_runtime_is_down_and_the_release_waits(): void
    {
        $this->runtimeIsDown();
        $flow = Flow::factory()->create();

        $response = $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}/publish", ['memo' => '공개']);

        $response->assertOk()->assertJsonPath('data.flow.live.ver', 1);
        $release = BotRelease::query()->where('bot_id', $flow->bot_id)->sole();
        $this->assertNull($release->delivered_at);
        $this->assertSame(1, $release->attempts);
        $this->getJson("/api/v1/bots/{$flow->bot_id}/release")
            ->assertOk()
            ->assertJsonPath('data.number', 1)
            ->assertJsonPath('data.pending', 1)
            ->assertJsonPath('data.deliveredAt', '')
            ->assertJsonPath('data.error', '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인한 뒤 다시 보내 주세요.');
    }

    public function test_runtime_rejection_keeps_the_release_waiting_with_its_reason(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response(['message' => '스냅샷의 모양이 맞지 않습니다.', 'errors' => ['skin 이 없습니다.']], 422)]);
        $bot = Bot::factory()->create();

        $release = app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertNull($release->delivered_at);
        $this->assertSame('대화 실행 서비스가 받지 않았습니다(422). skin 이 없습니다.', $release->last_error);
    }

    public function test_release_is_kept_but_not_sent_when_the_runtime_address_is_empty(): void
    {
        Http::fake();
        $bot = Bot::factory()->create();

        $release = app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertNull($release->delivered_at);
        $this->assertSame('대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않았습니다.', $release->last_error);
        Http::assertNothingSent();
    }

    public function test_redelivery_sends_waiting_releases_in_number_order(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create();
        $content = app(ReleasePublisher::class);
        BotRelease::factory()->create(['bot_id' => $bot->id, 'number' => 1]);
        $current = $content->sync($bot, 'test');
        BotRelease::query()->update(['delivered_at' => null]);
        Http::fake(['runtime.test/*' => Http::response(['serving' => true])]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/release/deliver");

        $response->assertOk()->assertJsonPath('data.number', 2)->assertJsonPath('data.pending', 0)->assertJsonPath('data.error', '');
        $this->assertSame(2, $current->number);
        Http::assertSentInOrder([
            fn (Request $request): bool => str_ends_with($request->url(), '/releases/1'),
            fn (Request $request): bool => str_ends_with($request->url(), '/releases/2'),
        ]);
    }

    public function test_release_number_continues_when_a_bot_is_recreated_with_the_same_id(): void
    {
        $this->runtimeAccepts();
        $publisher = app(ReleasePublisher::class);
        $bot = Bot::factory()->create(['id' => 'b1', 'name' => '처음 봇']);
        $publisher->sync($bot, 'first');
        $bot->delete();
        $again = Bot::factory()->create(['id' => 'b1', 'name' => '다시 만든 봇']);

        $release = $publisher->sync($again, 'recreated');

        $this->assertSame(2, $release->number);
        $this->assertSame('다시 만든 봇', $release->snapshot->name);
    }

    public function test_deliver_command_sends_waiting_releases_and_reports_what_is_left(): void
    {
        $this->runtimeAccepts();
        BotRelease::factory()->create(['bot_id' => 'b1', 'number' => 1]);
        BotRelease::factory()->delivered()->create(['bot_id' => 'b1', 'number' => 2]);

        // 명령은 run() 을 불러야 그 자리에서 실행된다(부르지 않으면 테스트가 끝날 때 실행된다)
        $this->artisan('releases:deliver')->expectsOutput('전달 1건, 남은 것 0건')->assertSuccessful()->run();

        Http::assertSentCount(1);
        $this->assertSame(0, BotRelease::query()->pending()->count());
    }

    public function test_deliver_command_fails_while_something_is_left(): void
    {
        $this->runtimeIsDown();
        BotRelease::factory()->create(['bot_id' => 'b1', 'number' => 1]);

        $this->artisan('releases:deliver')->expectsOutput('전달 0건, 남은 것 1건')->assertFailed()->run();

        $this->assertSame(1, BotRelease::query()->pending()->count());
    }

    public function test_deliver_command_takes_down_bots_that_no_longer_exist(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake([
            'runtime.test/internal/bots' => Http::response(['bots' => [['id' => 'b1', 'release' => 3], ['id' => 'gone', 'release' => 1]]]),
            'runtime.test/*' => Http::response(['removed' => true]),
        ]);
        Bot::factory()->create(['id' => 'b1']);
        BotRelease::factory()->delivered()->create(['bot_id' => 'b1', 'number' => 3]);
        BotRelease::factory()->create(['bot_id' => 'gone', 'number' => 2]);

        $this->artisan('releases:deliver')->expectsOutput('지운 봇을 내림: gone')->assertSuccessful()->run();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'http://runtime.test/internal/bots/gone' && $request->hasHeader('X-Internal-Secret', self::SECRET));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/internal/bots/b1'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '/internal/bots/gone/'));
        $this->assertSame(0, BotRelease::query()->where('bot_id', 'gone')->count(), '지운 봇의 못 보낸 릴리스는 다시 나가지 않게 지운다');
    }

    public function test_nothing_is_taken_down_while_there_are_no_bots_at_all(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        Http::fake(['runtime.test/*' => Http::response(['bots' => [['id' => 'b1', 'release' => 3]]])]);

        $withdrawn = app(ReleasePublisher::class)->withdrawRemoved();

        $this->assertSame([], $withdrawn);
        Http::assertNothingSent();
    }

    public function test_taking_down_removed_bots_waits_for_next_time_while_the_runtime_is_down(): void
    {
        $this->runtimeIsDown();
        Bot::factory()->create(['id' => 'b1']);

        $withdrawn = app(ReleasePublisher::class)->withdrawRemoved();

        $this->assertSame([], $withdrawn);
    }

    public function test_release_status_returns_404_for_an_unknown_bot(): void
    {
        $response = $this->getJson('/api/v1/bots/nobody/release');

        $response->assertNotFound();
    }
}
