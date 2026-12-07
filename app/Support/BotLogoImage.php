<?php

namespace App\Support;

use App\Models\Bot;

/**
 * 봇 로고 — 받을 그림 검사와 설정에 두는 모양.
 * png · jpg · webp 만 받는다(파일 이름이 아니라 그림 머리로 가린다). SVG 는 스크립트를 품을 수 있어 받지 않는다.
 * 설정의 skin.logo 에는 { type, hash, width, height, bytes } 만 두고, 그림은 bot_logos 에 둔다.
 * 릴리스에는 그림(base64)까지 실어 대화 실행 서비스가 채팅 화면에 내준다.
 */
final class BotLogoImage
{
    /** 파일 크기 상한(KB) — 릴리스마다 실리므로 작게 둔다 */
    public const MAX_KB = 256;

    /** 가로 · 세로 픽셀 범위 */
    public const MIN_PX = 16;

    public const MAX_PX = 1024;

    private const TYPES = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp'];

    /**
     * 그림을 검사한다. 맞으면 설정에 둘 모양, 아니면 고칠 말.
     *
     * @return array{type: string, hash: string, width: int, height: int, bytes: int}|string
     */
    public static function inspect(string $bytes): array|string
    {
        if (strlen($bytes) > self::MAX_KB * 1024) {
            return '로고는 '.self::MAX_KB.'KB 까지 올릴 수 있습니다. 크기를 줄여 주세요.';
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! isset(self::TYPES[$info[2]])) {
            return '로고는 png · jpg · webp 그림만 올릴 수 있습니다(SVG 는 받지 않습니다).';
        }
        [$width, $height] = $info;
        if ($width < self::MIN_PX || $height < self::MIN_PX || $width > self::MAX_PX || $height > self::MAX_PX) {
            return '로고는 가로 · 세로 '.self::MIN_PX.'~'.self::MAX_PX."픽셀이어야 합니다(이 그림은 {$width}×{$height}).";
        }

        return ['type' => self::TYPES[$info[2]], 'hash' => substr(hash('sha256', $bytes), 0, 16), 'width' => $width, 'height' => $height, 'bytes' => strlen($bytes)];
    }

    /**
     * 저장된 설정의 로고 모양(없으면 null)
     *
     * @param  array<string, mixed>|null  $settings
     * @return array<string, mixed>|null
     */
    public static function metaOf(?array $settings): ?array
    {
        $logo = $settings['skin']['logo'] ?? null;

        return is_array($logo) && is_string($logo['hash'] ?? null) ? $logo : null;
    }

    /**
     * 관리자가 보낸 설정에서 로고는 버리고 서버에 있는 것을 다시 넣는다 — 로고는 올리기 · 지우기 API 로만 바뀐다
     *
     * @param  array<string, mixed>  $next
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>
     */
    public static function keep(array $next, ?array $stored): array
    {
        if (is_array($next['skin'] ?? null)) {
            unset($next['skin']['logo']);
        }
        $meta = self::metaOf($stored);
        if ($meta !== null) {
            $next['skin'] = [...(is_array($next['skin'] ?? null) ? $next['skin'] : []), 'logo' => $meta];
        }

        return $next;
    }

    /** 관리자 화면이 그림을 받는 주소(판이 바뀌면 주소도 바뀐다) */
    public static function adminUrl(Bot $bot, string $hash): string
    {
        return "/api/v1/bots/{$bot->id}/logo?v={$hash}";
    }
}
