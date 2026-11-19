<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_bot_without_saved_settings_gets_the_default_skin_and_intro(): void
    {
        Bot::factory()->create(['name' => '매장 예약 봇']);

        $response = $this->getJson('/api/v1/bots');

        $response->assertOk()
            ->assertJsonPath('data.0.settings.skin.preset', 'sky')
            ->assertJsonPath('data.0.settings.skin.title', '매장 예약 봇')
            ->assertJsonPath('data.0.settings.intro.use', true)
            ->assertJsonPath('data.0.settings.intro.menus', []);
    }

    public function test_saved_settings_are_laid_over_the_defaults_and_go_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();
        $settings = [
            'skin' => ['brand' => '#0F7B5F', 'radius' => 16],
            'intro' => ['menus' => [['label' => '예약 변경', 'say' => '예약 바꾸고 싶어요', 'icon' => 'calendar']]],
        ];

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => $settings]);

        $response->assertOk()->assertJsonPath('data.settings.skin.brand', '#0F7B5F')->assertJsonPath('data.settings.skin.botBg', '#F1F3F5');
        $this->assertSame('#0F7B5F', $bot->fresh()->settings['skin']['brand']);
        $snapshot = BotRelease::query()->where('bot_id', $bot->id)->sole()->snapshot;
        $this->assertSame('#0F7B5F', $snapshot->skin->brand);
        $this->assertSame('#F1F3F5', $snapshot->skin->botBg);
        $this->assertSame('예약 바꾸고 싶어요', $snapshot->intro->menus[0]->say);
    }

    public function test_bad_skin_color_returns_422_with_message_and_saves_nothing(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => 'blue']]]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['settings' => '스킨 색 brand 는 #RRGGBB 로 넣어 주세요.']);
        $this->assertNull($bot->fresh()->settings);
        $this->assertSame(0, BotRelease::query()->count());
    }

    public function test_intro_menu_without_text_to_send_returns_422_with_message(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['menus' => [['label' => '예약 변경', 'say' => '']]]]]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['settings' => '빠른 메뉴 1번: 버튼 이름과 보낼 말을 모두 넣어 주세요.']);
        $this->assertNull($bot->fresh()->settings);
    }

    public function test_more_than_eight_intro_menus_returns_422_with_message(): void
    {
        $bot = Bot::factory()->create();
        $menus = array_fill(0, 9, ['label' => '메뉴', 'say' => '안내해 주세요']);

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['menus' => $menus]]]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['settings' => '빠른 메뉴는 8개까지 넣을 수 있습니다.']);
        $this->assertNull($bot->fresh()->settings);
    }
}
