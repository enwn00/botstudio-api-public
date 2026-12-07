<?php

namespace App\Support;

/**
 * 받침에 따라 조사를 고른다 — 대화 실행 서비스 · 관리자 화면의 josa.ts 와 같은 규칙.
 * 숫자는 끝자리를 읽는 소리로 본다(1 · 7 · 8 → ㄹ, 3 → ㅁ, 6 → ㄱ, 0 → ㅇ). 한글 · 숫자가 아닌 끝 글자는 받침 없음으로 본다.
 */
final class Josa
{
    private const DIGIT_FINAL = ['0' => 'ㅇ', '1' => 'ㄹ', '2' => '', '3' => 'ㅁ', '4' => '', '5' => '', '6' => 'ㄱ', '7' => 'ㄹ', '8' => 'ㄹ', '9' => ''];

    /** 끝 글자의 받침 — 없으면 빈 글자, ㄹ 이면 'ㄹ', 그 밖은 'x' */
    public static function finalOf(string $word): string
    {
        $ch = mb_substr((string) preg_replace('/[」』)\]\s]+$/u', '', $word), -1);
        if (preg_match('/^[0-9]$/', $ch) === 1) {
            return self::DIGIT_FINAL[$ch];
        }
        $code = mb_ord($ch === '' ? ' ' : $ch);
        if ($code < 0xAC00 || $code > 0xD7A3) {
            return '';
        }
        $f = ($code - 0xAC00) % 28;

        return $f === 0 ? '' : ($f === 8 ? 'ㄹ' : 'x');
    }

    public static function eunneun(string $word): string
    {
        return self::finalOf($word) !== '' ? '은' : '는';
    }
}
