<?php

namespace App\Support;

/**
 * 값 설정 여러 줄 · 들어갈 때 비우기(4-CTX)의 저장 규칙 — 대화 실행 서비스 · 관리자 화면의 rules.ts(ctxNodeErrors)와 같은 차례 · 상한 · 문장.
 * 사례 파일 tests/Unit/Support/set-rules.json 을 세 곳이 같이 읽는다.
 *
 * 값 설정 노드 cfg: 옛 모양 { key, value } 는 그대로 받는다(화면 검사만 본다). 새 모양 { lines: [줄 …] }의 줄은
 * { op: "set", key, value } · { op: "clear", keys: [이름 …] } · { op: "clear", scope: "flow" | "all", keep?: [이름 …] }.
 * 들어갈 때 비우기는 노드의 clear 칸(시작 노드 빼고): { keys } 또는 { scope, keep? }.
 */
class SetRules
{
    public const LIMITS = ['lines' => 20, 'keys' => 50];

    private const KEY = '/^[a-z][a-z0-9_]{0,40}$/';

    /** @return list<string> 노드 하나의 저장 막는 오류 */
    public static function errors(object $node, string $T): array
    {
        $errors = ($node->type ?? '') === 'set' ? self::lineErrors($node->cfg ?? null, $T) : [];
        if (property_exists($node, 'clear')) {
            $errors = [...$errors, ...(($node->type ?? '') === 'start'
                ? ["{$T}: 시작 노드에는 「들어갈 때 비우기」를 둘 수 없습니다 — 시작 다음 노드에 두세요(시작 슬롯은 남길 이름에 넣으세요)"]
                : self::clearErrors($node->clear, "{$T} 들어갈 때 비우기"))];
        }

        return $errors;
    }

    /**
     * 시작 노드의 선이 바로 닿는 노드의 들어갈 때 비우기(이 흐름 값 · 시스템 값 빼고 전부)가 시작 인텐트 슬롯까지 지우면 경고 문장, 아니면 null.
     * rules.ts(startSlotWarning)와 같은 문장이다. 이 서비스의 저장 검사는 막는 오류만 돌려주므로 저장을 막지 않는다(경고는 관리자 화면의 문제 탭이 보인다).
     *
     * @param  list<string>  $slots  시작 인텐트의 슬롯 이름
     */
    public static function startSlotWarning(object $node, string $T, array $slots): ?string
    {
        $clear = ($node->type ?? '') !== 'start' && property_exists($node, 'clear') ? $node->clear : null;
        if (! is_object($clear) || ! in_array($clear->scope ?? null, ['flow', 'all'], true)) {
            return null;
        }
        $keep = is_array($clear->keep ?? null) ? $clear->keep : [];
        $lost = array_values(array_filter($slots, fn (string $k): bool => ! in_array($k, $keep, true)));

        return $lost === [] ? null : "{$T}에 들어갈 때 비우기가 시작 슬롯(".implode(', ', $lost).')도 지웁니다 — 남기려면 남길 이름에 넣으세요';
    }

    /** @return list<string> 값 설정 줄 — 새 모양(lines)만 본다 */
    private static function lineErrors(mixed $cfg, string $T): array
    {
        if (! is_object($cfg) || ! property_exists($cfg, 'lines')) {
            return [];
        }
        if (! is_array($cfg->lines) || $cfg->lines === []) {
            return ["{$T}: 값 설정 줄이 없습니다"];
        }
        $errors = [];
        if (count($cfg->lines) > self::LIMITS['lines']) {
            $errors[] = "{$T}: 값 설정은 ".self::LIMITS['lines'].'줄까지입니다';
        }
        foreach (array_values($cfg->lines) as $i => $line) {
            $W = "{$T} ".($i + 1).'번째 줄';
            $op = is_object($line) ? ($line->op ?? null) : null;
            if ($op === 'set') {
                $key = is_string($line->key ?? null) ? $line->key : '';
                if (str_starts_with($key, 'sys_')) {
                    $errors[] = "{$W}: 「sys_」로 시작하는 시스템 값에는 넣을 수 없습니다";
                } elseif (preg_match(self::KEY, $key) !== 1) {
                    $errors[] = "{$W}: 저장 이름을 영문 소문자로 넣어 주세요";
                }
                if (property_exists($line, 'value') && ! is_string($line->value)) {
                    $errors[] = "{$W}: 값은 글자여야 합니다";
                }
            } elseif ($op === 'clear') {
                $errors = [...$errors, ...self::clearErrors($line, $W)];
            } else {
                $errors[] = "{$W}: 값 넣기 · 비우기 중 하나여야 합니다";
            }
        }

        return $errors;
    }

    /** @return list<string> 비우기 줄 · 들어갈 때 비우기 */
    public static function clearErrors(mixed $clear, string $W): array
    {
        $named = is_object($clear) && ! property_exists($clear, 'scope');
        $shapeOk = is_object($clear)
            && ($named ? is_array($clear->keys ?? null) : in_array($clear->scope, ['flow', 'all'], true))
            && (! property_exists($clear, 'keep') || is_array($clear->keep));
        if (! $shapeOk) {
            return ["{$W}: 비우기 범위는 고른 이름 · 이 흐름 값 · 시스템 값 빼고 전부 중 하나입니다"];
        }
        $list = array_values($named ? $clear->keys : ($clear->keep ?? []));
        $what = $named ? '비울 이름' : '남길 이름';
        $errors = [];
        if ($named && $list === []) {
            $errors[] = "{$W}: 비울 이름을 고르세요";
        }
        if (count($list) > self::LIMITS['keys']) {
            $errors[] = "{$W}: {$what}은 ".self::LIMITS['keys'].'개까지입니다';
        }
        foreach ($list as $key) {
            $text = is_string($key) || is_int($key) || is_float($key) ? (string) $key : '';
            if (! is_string($key) || preg_match(self::KEY, $key) !== 1) {
                $errors[] = "{$W}: {$what} 「{$text}」 — 저장 이름 규칙(영문 소문자로 시작)에 맞지 않습니다";
            } elseif ($named && str_starts_with($key, 'sys_')) {
                $errors[] = "{$W}: 「{$key}」".Josa::eunneun($key).' 시스템 값이라 비울 수 없습니다';
            }
        }

        return $errors;
    }
}
