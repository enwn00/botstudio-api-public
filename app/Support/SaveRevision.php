<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 저장 충돌 막기 — 화면은 불러온 값의 판(rev)을 들고 있다가 저장할 때 baseRev 로 보낸다.
 * 그 사이 다른 탭 · 다른 사람이 저장해 판이 달라졌으면 덮어쓰지 않고 409 를 돌려준다(baseRev 를 보내지 않으면 묻지 않고 저장 — 예전 화면과 맞춤).
 * 판은 저장된 내용에서 바로 만든다(키 순서를 정리한 JSON 의 해시). MySQL JSON 열이 키 순서를 바꿔 돌려줘도 같은 값이 나온다.
 */
final class SaveRevision
{
    public const CONFLICT = '다른 곳에서 먼저 저장했습니다. 덮어쓸지 다시 확인해 주세요.';

    public static function of(mixed ...$parts): string
    {
        return substr(sha1((string) json_encode(self::canonical($parts), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)), 0, 16);
    }

    /** 보낸 baseRev 가 지금 판과 다르면 409 */
    public static function guard(object $body, string $current): void
    {
        if (! property_exists($body, 'baseRev') || ! is_string($body->baseRev) || $body->baseRev === '' || hash_equals($current, $body->baseRev)) {
            return;
        }
        throw new HttpResponseException(response()->json(['message' => self::CONFLICT, 'code' => 'conflict', 'rev' => $current], 409));
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = (array) $value;
            ksort($value);

            return (object) array_map(self::canonical(...), $value);
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);

                return (object) array_map(self::canonical(...), $value);
            }

            return array_map(self::canonical(...), $value);
        }

        return $value;
    }
}
