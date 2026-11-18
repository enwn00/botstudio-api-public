<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_bot_gives_only_published_and_active_flows(): void
    {
        $bot = Bot::factory()->create();
        $liveGraph = FlowFactory::startOnlyGraph('운영 중인 인텐트');
        Flow::factory()->for($bot)->published(3, $liveGraph)->create(['flow_key' => 'f_live', 'graph' => FlowFactory::startOnlyGraph('고치는 중인 인텐트')]);
        Flow::factory()->for($bot)->create(['flow_key' => 'f_draft']);
        Flow::factory()->for($bot)->published()->create(['flow_key' => 'f_off', 'active' => false]);

        $response = $this->getJson("/api/chat/v1/bots/{$bot->id}")->assertOk();

        $response->assertJsonCount(1, 'data.flows')
            ->assertJsonPath('data.flows.0.id', 'f_live')
            ->assertJsonPath('data.flows.0.ver', 3)
            ->assertJsonPath('data.flows.0.graph.nodes.0.cfg.intent', '운영 중인 인텐트');
        $this->assertStringNotContainsString('고치는 중인 인텐트', $response->getContent());
    }

    public function test_chat_bot_hides_admin_only_fields(): void
    {
        $bot = Bot::factory()->create(['evals' => [['예약 바꾸고 싶어요', '예약 변경']], 'contexts' => [['name' => 'member_no', 'desc' => '회원번호', 'group' => '회원']]]);

        $data = $this->getJson("/api/chat/v1/bots/{$bot->id}")->assertOk()->json('data');

        $this->assertSame(['id', 'name', 'channels', 'skin', 'intro', 'intents', 'entities', 'nlu', 'flows'], array_keys($data));
    }

    public function test_chat_bot_falls_back_to_default_skin_and_intro(): void
    {
        $bot = Bot::factory()->create(['name' => '매장 예약 봇']);

        $this->getJson("/api/chat/v1/bots/{$bot->id}")
            ->assertOk()
            ->assertJsonPath('data.skin.preset', 'sky')
            ->assertJsonPath('data.skin.title', '매장 예약 봇')
            ->assertJsonPath('data.intro.use', true)
            ->assertJsonPath('data.intro.menus', []);
    }

    public function test_saved_settings_reach_the_chat_page(): void
    {
        $bot = Bot::factory()->create();
        $settings = [
            'skin' => ['brand' => '#0F7B5F', 'radius' => 16],
            'intro' => ['menus' => [['label' => '예약 변경', 'say' => '예약 바꾸고 싶어요', 'icon' => 'calendar']]],
        ];

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => $settings])
            ->assertOk()
            ->assertJsonPath('data.settings.skin.brand', '#0F7B5F');

        $this->assertSame('#0F7B5F', $bot->fresh()->settings['skin']['brand']);

        $this->getJson("/api/chat/v1/bots/{$bot->id}")
            ->assertOk()
            ->assertJsonPath('data.skin.brand', '#0F7B5F')
            ->assertJsonPath('data.skin.botBg', '#F1F3F5')
            ->assertJsonPath('data.intro.menus.0.say', '예약 바꾸고 싶어요');
    }

    public function test_bad_skin_color_returns_422_with_message_and_saves_nothing(): void
    {
        $bot = Bot::factory()->create();

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => 'blue']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['settings' => '스킨 색 brand 는 #RRGGBB 로 넣어 주세요.']);

        $this->assertNull($bot->fresh()->settings);
    }

    public function test_intro_menu_without_text_to_send_returns_422_with_message(): void
    {
        $bot = Bot::factory()->create();

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['menus' => [['label' => '예약 변경', 'say' => '']]]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['settings' => '빠른 메뉴 1번: 버튼 이름과 보낼 말을 모두 넣어 주세요.']);
    }

    public function test_more_than_eight_intro_menus_returns_422_with_message(): void
    {
        $bot = Bot::factory()->create();
        $menus = array_fill(0, 9, ['label' => '메뉴', 'say' => '안내해 주세요']);

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['menus' => $menus]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['settings' => '빠른 메뉴는 8개까지 넣을 수 있습니다.']);
    }

    public function test_chat_bot_list_shows_only_bots_with_something_published(): void
    {
        $ready = Bot::factory()->create(['name' => '운영 중인 봇']);
        Flow::factory()->for($ready)->published()->create();
        $notReady = Bot::factory()->create(['name' => '만드는 중인 봇']);
        Flow::factory()->for($notReady)->create();

        $this->getJson('/api/chat/v1/bots')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', '운영 중인 봇');
    }

    public function test_unknown_bot_returns_404(): void
    {
        $this->getJson('/api/chat/v1/bots/nope')->assertNotFound();
    }
}
