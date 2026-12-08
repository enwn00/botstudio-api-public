<?php

namespace Tests\Unit\Support;

use App\Support\BotSettings;
use PHPUnit\Framework\TestCase;

/**
 * 스킨 · 인트로의 기본값 합치기와 검사 — HTTP 없이 본다. 저장이 이 결과로 막히는 것은 SettingsApiTest 가 본다.
 */
class BotSettingsTest extends TestCase
{
    public function test_saved_values_are_laid_over_defaults_that_use_the_bot_name(): void
    {
        $merged = BotSettings::merged('공유오피스', ['skin' => ['brand' => '#112233'], 'intro' => 'broken']);

        $this->assertSame('#112233', $merged['skin']['brand']);
        $this->assertSame('#BCD7E4', $merged['skin']['headerBg']);
        $this->assertSame('공유오피스', $merged['skin']['title']);
        $this->assertSame("안녕하세요.\n공유오피스\n상담 챗봇이에요.", $merged['intro']['greeting']);
    }

    public function test_valid_settings_have_no_errors(): void
    {
        $settings = ['skin' => ['brand' => '#0a78c2', 'radius' => 24], 'intro' => ['menus' => [['label' => '예약', 'say' => '예약할래요']]]];

        $this->assertSame([], BotSettings::errors($settings));
    }

    public function test_color_and_radius_errors_name_the_field(): void
    {
        $errors = BotSettings::errors(['skin' => ['brand' => 'blue', 'meFg' => '#12345', 'radius' => 25]]);

        $this->assertSame([
            '스킨 색 brand 는 #RRGGBB 로 넣어 주세요.',
            '스킨 색 meFg 는 #RRGGBB 로 넣어 주세요.',
            '말풍선 둥글기는 0~24 사이로 넣어 주세요.',
        ], $errors);
    }

    public function test_menu_errors_point_at_the_menu_number(): void
    {
        $errors = BotSettings::errors(['intro' => ['menus' => [['label' => '예약', 'say' => '예약할래요'], ['label' => ' ', 'say' => '환불']]]]);

        $this->assertSame(['빠른 메뉴 2번: 버튼 이름과 보낼 말을 모두 넣어 주세요.'], $errors);
    }

    public function test_settings_of_the_wrong_shape_are_rejected(): void
    {
        $this->assertSame(['스킨 설정의 모양이 맞지 않습니다.'], BotSettings::errors(['skin' => 'blue']));
        $this->assertSame(['인트로 설정의 모양이 맞지 않습니다.'], BotSettings::errors(['intro' => 'hello']));
        $this->assertSame(['빠른 메뉴는 8개까지 넣을 수 있습니다.'], BotSettings::errors(['intro' => ['menus' => 'all']]));
    }

    public function test_resume_scope_takes_tab_or_browser_and_whole_hours_from_1_to_24(): void
    {
        $this->assertSame([], BotSettings::errors(['skin' => ['resume' => ['scope' => 'tab']]]));
        $this->assertSame([], BotSettings::errors(['skin' => ['resume' => ['scope' => 'browser', 'hours' => 1]]]));
        $this->assertSame([], BotSettings::errors(['skin' => ['resume' => ['scope' => 'browser', 'hours' => 24]]]));
        $hours = '이어 보기 시간은 1~24 사이의 정수로 넣어 주세요.';
        foreach ([0, 25, 2.5, '3', null] as $bad) {
            $this->assertSame([$hours], BotSettings::errors(['skin' => ['resume' => ['scope' => 'browser', 'hours' => $bad]]]), var_export($bad, true));
        }
        $this->assertSame(['대화 이어 보기는 「탭마다 새 대화」 또는 「이 브라우저에서 이어 보기」로 넣어 주세요.'], BotSettings::errors(['skin' => ['resume' => ['scope' => 'device']]]));
        $this->assertSame(['대화 이어 보기 설정의 모양이 맞지 않습니다.'], BotSettings::errors(['skin' => ['resume' => 'browser']]));
        $this->assertSame(['scope' => 'browser', 'hours' => 2], BotSettings::normalizeResume(['scope' => 'browser', 'extra' => 'x']));
    }
}
