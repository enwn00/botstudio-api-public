<?php

namespace Tests\Feature;

use App\Http\Resources\FlowResource;
use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Support\ReleasePublisher;
use App\Support\ReleaseSnapshot;
use App\Support\SaveRevision;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 저장 충돌 막기(UIUX G1) — 다른 곳에서 먼저 저장했으면 409, 릴리스의 시나리오 이름은 공개본 이름(G3) */
class SaveConflictApiTest extends TestCase
{
    use RefreshDatabase;

    private function runtimeAccepts(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'secret-for-tests-0123456789']);
        Http::fake(['runtime.test/*' => Http::response(['serving' => true])]);
    }

    public function test_flow_save_with_an_old_rev_is_refused_and_the_current_one_passes(): void
    {
        $flow = Flow::factory()->create(['flow_key' => 'f_change']);
        $url = "/api/v1/bots/{$flow->bot_id}/flows/f_change";
        $revOf = fn () => collect($this->getJson('/api/v1/bots')->json('data.0.flows'))->firstWhere('id', 'f_change')['rev'];
        $rev = $revOf();
        $this->assertIsString($rev);

        // 다른 탭이 먼저 저장 — 판이 바뀐다
        $this->putJson($url, ['name' => '탭 A', 'baseRev' => $rev])->assertOk();
        $this->putJson($url, ['name' => '탭 B', 'baseRev' => $rev])
            ->assertStatus(409)->assertJsonPath('code', 'conflict')->assertJsonPath('message', SaveRevision::CONFLICT);
        $this->assertSame('탭 A', $flow->fresh()->name);

        // 지금 판으로 보내면 저장되고, baseRev 를 빼면 묻지 않고 저장(덮어쓰기)
        $fresh = $revOf();
        $this->assertNotSame($rev, $fresh);
        $this->putJson($url, ['name' => '탭 B', 'baseRev' => $fresh])->assertOk();
        $this->putJson($url, ['name' => '덮어씀'])->assertOk();
        $this->assertSame('덮어씀', $flow->fresh()->name);
    }

    public function test_rev_ignores_key_order(): void
    {
        $this->assertSame(SaveRevision::of(['a' => 1, 'b' => ['y' => 2, 'x' => 1]]), SaveRevision::of((object) ['b' => (object) ['x' => 1, 'y' => 2], 'a' => 1]));
        $this->assertNotSame(SaveRevision::of([1, 2]), SaveRevision::of([2, 1]));
    }

    public function test_settings_and_knowledge_saves_check_the_rev_too(): void
    {
        $bot = Bot::factory()->create();
        $bots = fn () => collect($this->getJson('/api/v1/bots')->json('data'))->firstWhere('id', $bot->id);
        $old = $bots()['settingsRev'];
        $settings = $bots()['settings'];
        $settings['skin']['title'] = '먼저';
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => $settings, 'settingsBaseRev' => $old])->assertOk();
        $settings['skin']['title'] = '나중';
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => $settings, 'settingsBaseRev' => $old])->assertStatus(409);
        $this->assertSame('먼저', $bot->fresh()->settings['skin']['title']);

        $doc = $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['id' => 'refund', 'title' => '환불', 'body' => "## 환불\n7일 안에 됩니다."])->json('data');
        $this->putJson("/api/v1/bots/{$bot->id}/knowledge/refund", ['body' => "## 환불\n14일 안에 됩니다.", 'baseRev' => $doc['rev']])->assertOk();
        $this->putJson("/api/v1/bots/{$bot->id}/knowledge/refund", ['body' => "## 환불\n30일 안에 됩니다.", 'baseRev' => $doc['rev']])->assertStatus(409);
    }

    public function test_intent_entity_and_context_saves_check_their_own_revs(): void
    {
        $this->runtimeAccepts();
        $bot = Bot::factory()->create();
        $url = "/api/v1/bots/{$bot->id}";
        $first = $this->getJson('/api/v1/bots')->json('data.0');
        $intents = $first['intents'];

        // 탭 A 가 예시를 더해 저장 — 새 판을 받는다
        $intents[0]['examples'][] = ['text' => 'QA 탭A 예시', 'trained' => false];
        $saved = $this->patchJson($url, ['intents' => $intents, 'nluBaseRev' => $first['nluRev']])->assertOk()->json('data');
        $this->assertNotSame($first['nluRev'], $saved['nluRev']);
        $this->assertSame($first['contextsRev'], $saved['contextsRev'], '인텐트를 저장해도 변수 판은 그대로');

        // 옛 목록의 탭 B — 인텐트든 엔터티든 옛 판이면 409, A 의 예시는 남는다
        $this->patchJson($url, ['intents' => $first['intents'], 'nluBaseRev' => $first['nluRev']])
            ->assertStatus(409)->assertJson(['code' => 'conflict', 'rev' => $saved['nluRev']]);
        $this->patchJson($url, ['entities' => $first['entities'], 'nluBaseRev' => $first['nluRev']])->assertStatus(409);
        $this->assertStringContainsString('QA 탭A 예시', (string) json_encode($bot->fresh()->intents, JSON_UNESCAPED_UNICODE));
        // 판을 보내지 않는 예전 화면 · 새 판은 저장된다
        $this->patchJson($url, ['entities' => $first['entities'], 'nluBaseRev' => $saved['nluRev']])->assertOk();

        // 변수도 같은 방식
        $ctx = $this->patchJson($url, ['contexts' => [['name' => 'status', 'desc' => '상태']], 'contextsBaseRev' => $first['contextsRev']])->assertOk()->json('data.contextsRev');
        $this->patchJson($url, ['contexts' => [], 'contextsBaseRev' => $first['contextsRev']])->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->assertCount(1, $bot->fresh()->contexts);
        $this->patchJson($url, ['contexts' => [], 'contextsBaseRev' => $ctx])->assertOk();
    }

    public function test_release_uses_the_published_name_not_the_draft_name(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create(['flow_key' => 'f_change', 'name' => '예약 변경']);
        $this->postJson("/api/v1/bots/{$flow->bot_id}/flows/f_change/publish", ['memo' => '첫 공개'])->assertOk();
        $this->putJson("/api/v1/bots/{$flow->bot_id}/flows/f_change", ['name' => '초안 이름'])->assertOk();

        $latest = BotRelease::query()->where('bot_id', $flow->bot_id)->orderByDesc('number')->first();
        $names = array_column(json_decode(json_encode($latest->snapshot), true)['flows'] ?? [], 'name');
        $this->assertContains('예약 변경', $names);
        $this->assertNotContains('초안 이름', $names);
        // 이름만 바꾼 초안 저장은 고객에게 나가는 내용이 같아 새 릴리스를 만들지 않는다
        $this->assertSame(1, BotRelease::query()->where('bot_id', $flow->bot_id)->count());
    }

    public function test_release_name_of_a_flow_without_live_name_falls_back_to_its_publish_record(): void
    {
        // live_name 칸을 넣기 전에 공개한 흐름 — 공개 이력의 이름, 이력도 없으면 지금 이름(예전 그대로)
        $flow = Flow::factory()->create(['flow_key' => 'f_old', 'name' => '새 초안 이름', 'live_version' => 2, 'live_graph' => (object) ['nodes' => [], 'edges' => []], 'live_name' => null]);
        FlowPublish::create(['bot_id' => $flow->bot_id, 'flow_key' => 'f_old', 'flow_name' => '첫 이름', 'version' => 1, 'memo' => '', 'published_at' => now()]);
        FlowPublish::create(['bot_id' => $flow->bot_id, 'flow_key' => 'f_old', 'flow_name' => '공개한 이름', 'version' => 2, 'memo' => '', 'published_at' => now()]);
        $name = fn (): string => collect(ReleaseSnapshot::content($flow->bot->fresh())['flows'])->firstWhere('id', 'f_old')['name'];
        $this->assertSame('공개한 이름', $name());

        FlowPublish::query()->where('flow_key', 'f_old')->delete();
        $this->assertSame('새 초안 이름', $name(), '이력이 없으면 지금 이름');
        $flow->update(['live_name' => '운영 이름']);
        $this->assertSame('운영 이름', $name(), 'live_name 이 있으면 그것');
    }

    public function test_renaming_a_seeded_flow_draft_does_not_make_a_new_release(): void
    {
        $this->runtimeAccepts();
        $this->seed(PrototypeSeeder::class);
        $bot = Bot::findOrFail('b1');
        $this->assertSame(0, Flow::where('bot_id', 'b1')->whereNotNull('live_version')->whereNull('live_name')->count(), '처음 데이터의 운영 흐름은 공개 이름을 가진다');
        app(ReleasePublisher::class)->sync($bot, 'test');
        $count = BotRelease::query()->where('bot_id', 'b1')->count();

        $this->putJson('/api/v1/bots/b1/flows/f_change', ['name' => '예약 변경 초안'])->assertOk();
        $this->assertSame($count, BotRelease::query()->where('bot_id', 'b1')->count(), '이름만 바꾼 초안은 새 릴리스를 만들지 않는다');
        $names = array_column(ReleaseSnapshot::content($bot->fresh())['flows'], 'name');
        $this->assertContains('예약 변경', $names);
        $this->assertNotContains('예약 변경 초안', $names);
    }

    public function test_customer_name_is_saved_published_and_sent_only_when_set(): void
    {
        $this->runtimeAccepts();
        $flow = Flow::factory()->create(['flow_key' => 'f_change', 'name' => '예약 변경']);
        $url = "/api/v1/bots/{$flow->bot_id}/flows/f_change";
        $before = FlowResource::revOf($flow->fresh());
        $this->assertSame(SaveRevision::of($flow->name, $flow->fresh()->graph), $before, '고객용 이름이 없는 흐름의 판은 예전 값 그대로');
        $this->postJson("{$url}/publish", ['memo' => '첫 공개'])->assertOk();
        $first = BotRelease::query()->where('bot_id', $flow->bot_id)->orderByDesc('number')->first();
        $this->assertArrayNotHasKey('customerName', json_decode(json_encode($first->snapshot), true)['flows'][0], '비어 있으면 릴리스에 싣지 않는다');

        $this->putJson($url, ['customerName' => str_repeat('가', 41)])->assertStatus(422)->assertJsonValidationErrors('customerName');
        $saved = $this->putJson($url, ['customerName' => '  예약 바꾸기  '])->assertOk()->json('data');
        $this->assertSame('예약 바꾸기', $saved['customerName']);
        $this->assertNotSame($before, $saved['rev']);
        $this->assertSame(1, BotRelease::query()->where('bot_id', $flow->bot_id)->count(), '초안만 바꾸면 릴리스는 그대로');

        $this->postJson("{$url}/publish", ['memo' => '고객용 이름'])->assertOk();
        $latest = BotRelease::query()->where('bot_id', $flow->bot_id)->orderByDesc('number')->first();
        $sent = json_decode(json_encode($latest->snapshot), true)['flows'][0];
        $this->assertSame(['예약 변경', '예약 바꾸기'], [$sent['name'], $sent['customerName']]);

        $this->putJson($url, ['customerName' => ''])->assertOk()->assertJsonPath('data.customerName', null);
    }
}
