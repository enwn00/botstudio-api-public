<?php

namespace App\Support;

/**
 * 등록 API 도구의 요청 헤더 값(API 키 같은 비밀)을 잠근다 — 봇 설정 · 릴리스에는 잠근 값만 두고, 관리자 화면에는 값을 돌려주지 않는다.
 * 실행 서비스(runtime src/engine/tool-secret.ts)가 같은 방식으로 풀어 도구를 부를 때만 쓴다.
 * 키는 두 서비스가 이미 함께 가진 INTERNAL_SECRET 에서 뽑는다(SHA-256 「tool-header-key:」 + 값). INTERNAL_SECRET 을 바꾸면 헤더 값을 다시 넣어야 한다.
 * 모양: 「v1.」 + base64url(IV 12바이트 + 태그 16바이트 + 암호문), AES-256-GCM.
 */
final class ToolSecret
{
    public const PREFIX = 'v1.';

    public static function seal(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('도구 헤더 값을 잠그지 못했습니다.');
        }

        return self::PREFIX.rtrim(strtr(base64_encode($iv.$tag.$cipher), '+/', '-_'), '=');
    }

    /** 잠근 값을 푼다 — 모양이 틀리거나 키가 다르면 null */
    public static function open(string $sealed): ?string
    {
        if (! str_starts_with($sealed, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(strtr(substr($sealed, strlen(self::PREFIX)), '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        $secret = (string) config('services.runtime.secret');
        if (strlen($secret) < 16) {
            throw new \RuntimeException('INTERNAL_SECRET 이 없어 도구 헤더 값을 잠글 수 없습니다.');
        }

        return hash('sha256', 'tool-header-key:'.$secret, true);
    }
}
