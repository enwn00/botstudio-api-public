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
}
