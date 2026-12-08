<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_bot_without_saved_guide_gets_the_default_guide_lines(): void
    {
        Bot::factory()->create();

        $this->getJson('/api/v1/bots')->assertOk()
            ->assertJsonPath('data.0.settings.intro.guide.use', true)
            ->assertJsonPath('data.0.settings.intro.guide.title', '처음이라면 이렇게 해 보세요')
            ->assertJsonPath('data.0.settings.intro.guide.resume', '입력 중에 궁금한 걸 물어보면, 답한 뒤 하던 입력으로 돌아와요.');
    }

    public function test_saved_guide_is_laid_over_the_default_one_field_at_a_time_and_goes_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['guide' => ['title' => ' 이렇게 써 보세요 ', 'ask' => '', 'extra' => 'x']]]]);

        $response->assertOk()
            ->assertJsonPath('data.settings.intro.guide.title', '이렇게 써 보세요')
            ->assertJsonPath('data.settings.intro.guide.ask', '')
            ->assertJsonPath('data.settings.intro.guide.flow', '단계별로 물어보며 신청까지 도와드려요.');
        $this->assertArrayNotHasKey('extra', $response->json('data.settings.intro.guide'));
        $this->assertStringContainsString($bot->name, $response->json('data.settings.intro.greeting'), '인트로의 다른 칸은 그대로 기본값');
        $guide = BotRelease::query()->where('bot_id', $bot->id)->sole()->snapshot->intro->guide;
        $this->assertSame(['use' => true, 'title' => '이렇게 써 보세요', 'flow' => '단계별로 물어보며 신청까지 도와드려요.', 'ask' => '', 'resume' => '입력 중에 궁금한 걸 물어보면, 답한 뒤 하던 입력으로 돌아와요.'], (array) $guide);
    }

    public function test_guide_turned_off_is_kept_with_default_lines(): void
    {
        $bot = Bot::factory()->create();

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['guide' => ['use' => false]]]])
            ->assertOk()
            ->assertJsonPath('data.settings.intro.guide.use', false)
            ->assertJsonPath('data.settings.intro.guide.title', '처음이라면 이렇게 해 보세요');
    }

    /** @return array<string, array{mixed, string}> */
    public static function badGuides(): array
    {
        return [
            '모양' => [['처음'], '안내 카드 설정의 모양이 맞지 않습니다.'],
            '사용 여부' => [['use' => 'yes'], '안내 카드 사용 여부는 켜기 · 끄기로 넣어 주세요.'],
            '제목 30자' => [['title' => str_repeat('가', 31)], '안내 카드 제목은 30자까지 넣을 수 있습니다.'],
            '셋째 줄 60자' => [['resume' => str_repeat('가', 61)], '안내 카드 셋째 줄(입력하다가 딴 질문하기)은 60자까지 넣을 수 있습니다.'],
            '글자 아님' => [['flow' => ['a']], '안내 카드 첫째 줄(메뉴로 시작하기)은 글자로 넣어 주세요.'],
        ];
    }

    #[DataProvider('badGuides')]
    public function test_bad_guide_returns_422_with_message_and_saves_nothing(mixed $guide, string $message): void
    {
        $bot = Bot::factory()->create();

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['guide' => $guide]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings' => $message]);
        $this->assertNull($bot->fresh()->settings);
    }

    public function test_handoff_message_is_saved_kept_and_sent_only_when_set(): void
    {
        $bot = Bot::factory()->create();
        $url = "/api/v1/bots/{$bot->id}";
        $this->getJson('/api/v1/bots')->assertJsonPath('data.0.settings.handoff.message', '');

        $this->patchJson($url, ['settings' => ['handoff' => ['message' => str_repeat('가', 301)]]])->assertStatus(422)->assertJsonValidationErrors('settings');
        $this->patchJson($url, ['settings' => ['handoff' => ['message' => '  담당 매니저에게 이어 드릴게요.  ']]])->assertOk()
            ->assertJsonPath('data.settings.handoff.message', '담당 매니저에게 이어 드릴게요.');
        $latest = fn (): object => BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->firstOrFail()->snapshot;
        $this->assertSame('담당 매니저에게 이어 드릴게요.', $latest()->handoff->message);

        // 스킨만 저장하는 화면이 상담사 연결 문구를 지우지 않는다
        $this->patchJson($url, ['settings' => ['skin' => ['brand' => '#0F7B5F']]])->assertOk()->assertJsonPath('data.settings.handoff.message', '담당 매니저에게 이어 드릴게요.');

        // 비우면 릴리스에서 빠진다(실행 서비스가 일반 문구를 씀)
        $this->patchJson($url, ['settings' => ['handoff' => ['message' => '']]])->assertOk();
        $this->assertObjectNotHasProperty('handoff', $latest());
    }

    public function test_resume_scope_is_saved_with_only_scope_and_hours_and_goes_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();
        $url = "/api/v1/bots/{$bot->id}";

        $this->patchJson($url, ['settings' => ['skin' => ['resume' => ['scope' => 'browser', 'hours' => 25]]]])
            ->assertStatus(422)->assertJsonValidationErrors('settings');
        $this->assertSame(0, BotRelease::query()->where('bot_id', $bot->id)->count());

        $this->patchJson($url, ['settings' => ['skin' => ['brand' => '#0F7B5F', 'resume' => ['scope' => 'browser', 'extra' => 'x']]]])
            ->assertOk()->assertJsonPath('data.settings.skin.resume', ['scope' => 'browser', 'hours' => 2]);
        $snapshot = BotRelease::query()->where('bot_id', $bot->id)->sole()->snapshot;
        $this->assertSame('browser', $snapshot->skin->resume->scope);
        $this->assertSame(2, $snapshot->skin->resume->hours);
    }

    public function test_bot_without_resume_setting_sends_no_resume_in_the_release(): void
    {
        $bot = Bot::factory()->create();

        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => '#0F7B5F']]])->assertOk();

        $snapshot = BotRelease::query()->where('bot_id', $bot->id)->sole()->snapshot;
        $this->assertObjectNotHasProperty('resume', $snapshot->skin);
    }
}
