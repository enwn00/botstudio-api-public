<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Support\ReleasePublisher;
use App\Support\VariableUsage;
use Database\Factories\FlowFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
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

    /** 값 설정 여러 줄 · 노드의 들어갈 때 비우기(4-CTX)는 저장 · 릴리스 · 되돌리기에서 모양 그대로 옮긴다. 틀리면 저장을 막는다 */
    public function test_set_lines_and_entry_clear_travel_unchanged_and_bad_ones_are_refused(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);
        $url = "/api/v1/bots/{$flow->bot_id}/flows/f_change";
        $lines = [['op' => 'set', 'key' => 'old_role', 'value' => '{role}'], ['op' => 'clear', 'keys' => ['role']], ['op' => 'clear', 'scope' => 'flow', 'keep' => ['keepme']]];
        $clear = ['scope' => 'all', 'keep' => ['old_role']];
        $graph = fn (array $set): array => ['nodes' => [
            ['id' => 'n1', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
            ['id' => 'n2', 'type' => 'set', 'title' => '값 정리', 'cfg' => $set, 'x' => 200, 'y' => 0],
            ['id' => 'n3', 'type' => 'message', 'title' => '안내', 'cfg' => ['text' => '다시 시작해요'], 'clear' => $clear, 'x' => 400, 'y' => 0],
        ], 'edges' => [['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2'], ['id' => 'e2', 'from' => 'n2', 'port' => '다음', 'to' => 'n3']]];

        $this->putJson($url, ['graph' => $graph(['lines' => [['op' => 'set', 'key' => 'sys_today', 'value' => '']]])])
            ->assertUnprocessable()->assertJsonFragment(['「값 정리」 1번째 줄: 「sys_」로 시작하는 시스템 값에는 넣을 수 없습니다']);
        $this->putJson($url, ['graph' => $graph(['lines' => $lines])])->assertOk();
        $this->postJson("{$url}/publish", ['memo' => '새 모양'])->assertOk();
        // 옛 모양으로 한 번 더 공개한 뒤 1판으로 되돌려도 새 모양 그대로
        $this->putJson($url, ['graph' => $graph(['key' => 'role', 'value' => ''])])->assertOk();
        $this->postJson("{$url}/publish", ['memo' => '옛 모양'])->assertOk();

        $first = BotRelease::query()->where('bot_id', $flow->bot_id)->where('reason', 'flow_published')->orderBy('number')->firstOrFail();
        $nodes = json_decode((string) json_encode($first->snapshot->flows[0]->graph->nodes), true);
        $this->assertSame($lines, $nodes[1]['cfg']['lines']);
        $this->assertSame($clear, $nodes[2]['clear']);
        $restored = $this->postJson("{$url}/versions/1/restore")->assertOk();
        $this->assertSame($lines, $restored->json('data.graph.nodes.1.cfg.lines'));
        $this->assertSame($clear, $restored->json('data.graph.nodes.2.clear'));
        // 쓰지 않는 변수 지우기 — 비우기에 고른 이름 · 남길 이름도 쓰는 곳이다
        $bot = Bot::findOrFail($flow->bot_id);
        $this->assertNotSame([], VariableUsage::where($bot, 'keepme'));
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

    /** 스냅샷(큰 JSON)을 든 채 정렬하면 MySQL 이 「Out of sort memory」로 실패한다 — 정렬하는 조회는 스냅샷을 읽지 않는다 */
    public function test_sorted_release_queries_never_read_the_snapshot(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);
        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/f_change/publish", ['memo' => '첫 공개'])->assertOk();
        BotRelease::query()->update(['delivered_at' => null]);
        $sorted = [];
        DB::listen(function (QueryExecuted $query) use (&$sorted): void {
            if (str_contains($query->sql, 'bot_releases') && str_contains($query->sql, 'order by')) {
                $sorted[] = $query->sql;
            }
        });

        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/f_change/publish", ['memo' => '둘째 공개'])->assertOk();
        $this->assertSame(0, app(ReleasePublisher::class)->deliverPending());
        BotRelease::query()->update(['delivered_at' => null]);
        $this->assertSame(BotRelease::query()->count(), app(ReleasePublisher::class)->deliverPending());
        $this->getJson("/api/v1/bots/{$flow->bot_id}/release")->assertOk();
        app(ReleasePublisher::class)->prune(1);

        $this->assertNotEmpty($sorted);
        foreach ($sorted as $sql) {
            $this->assertStringNotContainsString('select *', $sql);
            $this->assertStringNotContainsString('snapshot', $sql);
        }
        $this->assertSame(0, BotRelease::query()->pending()->count());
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
