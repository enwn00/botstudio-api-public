<?php

namespace App\Support;

/**
 * 챗봇 페이지에 보이는 설정(스킨 · 인트로)의 기본값과 합치기.
 * 저장된 값이 일부만 있어도 화면이 깨지지 않도록 항상 기본값 위에 덮어 돌려준다.
 */
class BotSettings
{
    /** 스킨에서 바꿀 수 있는 색 이름 — 모두 #RRGGBB 여야 한다 */
    public const COLOR_KEYS = ['brand', 'headerBg', 'headerFg', 'sheetBg', 'botBg', 'botFg', 'meBg', 'meFg'];

    public const MENU_ICONS = ['calendar', 'info', 'receipt', 'price', 'headset', 'clock', 'user', 'help'];

    /**
     * @return array{skin: array<string, mixed>, intro: array<string, mixed>}
     */
    public static function defaults(string $botName): array
    {
        return [
            'skin' => [
                'preset' => 'sky',
                'brand' => '#0A78C2',
                'headerBg' => '#BCD7E4',
                'headerFg' => '#2F4A5A',
                'sheetBg' => '#FFFFFF',
                'botBg' => '#F1F3F5',
                'botFg' => '#16191D',
                'meBg' => '#0A78C2',
                'meFg' => '#FFFFFF',
                'radius' => 12,
                'fontSize' => 'md',
                'avatar' => 'bot',
                'title' => $botName,
                'showTime' => true,
                'placeholder' => '궁금하신 내용을 입력해 주세요',
            ],
            'intro' => [
                'use' => true,
                'greeting' => "안녕하세요.\n{$botName}\n상담 챗봇이에요.",
                'highlight' => $botName,
                'sub' => "궁금한 점을 편하게 물어보세요.\n제가 도와드릴게요.",
                'menus' => [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $saved
     * @return array{skin: array<string, mixed>, intro: array<string, mixed>}
     */
    public static function merged(string $botName, ?array $saved): array
    {
        $base = self::defaults($botName);
        $saved ??= [];

        return [
            'skin' => array_merge($base['skin'], is_array($saved['skin'] ?? null) ? $saved['skin'] : []),
            'intro' => array_merge($base['intro'], is_array($saved['intro'] ?? null) ? $saved['intro'] : []),
        ];
    }

    /**
     * 관리자가 보낸 설정을 검사한다. 문제가 있으면 사람이 읽을 문장을 돌려준다.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function errors(array $settings): array
    {
        $errors = [];
        $skin = $settings['skin'] ?? [];
        if (! is_array($skin)) {
            return ['스킨 설정의 모양이 맞지 않습니다.'];
        }
        foreach (self::COLOR_KEYS as $key) {
            if (isset($skin[$key]) && ! preg_match('/^#[0-9a-fA-F]{6}$/', (string) $skin[$key])) {
                $errors[] = "스킨 색 {$key} 는 #RRGGBB 로 넣어 주세요.";
            }
        }
        if (isset($skin['radius']) && (! is_numeric($skin['radius']) || $skin['radius'] < 0 || $skin['radius'] > 24)) {
            $errors[] = '말풍선 둥글기는 0~24 사이로 넣어 주세요.';
        }
        $intro = $settings['intro'] ?? [];
        if (! is_array($intro)) {
            return [...$errors, '인트로 설정의 모양이 맞지 않습니다.'];
        }
        $menus = $intro['menus'] ?? [];
        if (! is_array($menus) || count($menus) > 8) {
            $errors[] = '빠른 메뉴는 8개까지 넣을 수 있습니다.';
        } else {
            foreach ($menus as $index => $menu) {
                if (! is_array($menu) || trim((string) ($menu['label'] ?? '')) === '' || trim((string) ($menu['say'] ?? '')) === '') {
                    $errors[] = '빠른 메뉴 '.($index + 1).'번: 버튼 이름과 보낼 말을 모두 넣어 주세요.';
                }
            }
        }

        return $errors;
    }
}
