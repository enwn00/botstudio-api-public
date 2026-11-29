<?php

namespace App\Support;

/**
 * 입력 폼 노드의 저장 · 공개 규칙 — 대화 실행 서비스 · 관리자 화면의 form.ts(formCfgErrors · formPublishErrors)와 같은 상한 · 문장.
 * 저장 규칙은 고쳐야만 돌 수 있는 것(이름 규칙 · 겹침 · 상한 · 크기 · 조건 순서), 공개 규칙은 만드는 중인 빈 것(항목 없음 · 보기 없음)이다.
 */
class FormRules
{
    public const LIMITS = ['fields' => 30, 'title' => 100, 'desc' => 500, 'label' => 40, 'options' => 100, 'option' => 100, 'cfgBytes' => 60 * 1024, 'value' => 500, 'values' => 50, 'valueBytes' => 16 * 1024];

    public const TYPES = ['radio', 'select', 'text', 'number', 'date', 'time', 'phone_verify', 'bizno'];

    private const PICK_TYPES = ['radio', 'select'];

    private const KEY = '/^[a-z][a-z0-9_]{0,40}$/';

    /**
     * @return list<array{key: string, label: string, type: string, options: list<string>, visible: array{target: string, op: string, value: string}|null}>
     */
    private static function fields(array $c): array
    {
        $out = [];
        foreach (is_array($c['fields'] ?? null) ? $c['fields'] : [] as $f) {
            if (! is_array($f)) {
                continue;
            }
            $v = is_array($f['visible'] ?? null) ? $f['visible'] : null;
            $out[] = [
                'key' => self::str($f['key'] ?? ''), 'label' => self::str($f['label'] ?? ''), 'type' => self::str($f['type'] ?? ''),
                'options' => is_array($f['options'] ?? null) ? array_map(fn (mixed $o): string => self::str($o), array_values($f['options'])) : [],
                'visible' => $v && self::str($v['target'] ?? '') !== '' ? ['target' => self::str($v['target']), 'op' => self::str($v['op'] ?? '') ?: 'eq', 'value' => self::str($v['value'] ?? '')] : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function cfg(mixed $cfg): array
    {
        $c = is_object($cfg) || is_array($cfg) ? json_decode((string) json_encode($cfg), true) : [];

        return is_array($c) ? $c : [];
    }

    /**
     * 저장을 막는 오류(노드 이름 $title 을 앞에 붙인 문장)
     *
     * @return list<string>
     */
    public static function errors(mixed $cfg, string $title): array
    {
        $c = self::cfg($cfg);
        $T = $title;
        $L = self::LIMITS;
        if (array_key_exists('fields', $c) && ! is_array($c['fields'])) {
            return ["{$T}: 입력 항목 목록의 모양이 맞지 않습니다"];
        }
        $out = [];
        $fields = self::fields($c);
        if (mb_strlen(self::str($c['title'] ?? '')) > $L['title']) {
            $out[] = "{$T}: 폼 제목은 {$L['title']}자까지입니다";
        }
        if (mb_strlen(self::str($c['desc'] ?? '')) > $L['desc']) {
            $out[] = "{$T}: 폼 안내 문구는 {$L['desc']}자까지입니다";
        }
        if (count($fields) > $L['fields']) {
            $out[] = "{$T}: 입력 항목은 {$L['fields']}개까지입니다";
        }
        $keys = array_column($fields, 'key');
        $made = [];
        foreach ($fields as $i => $f) {
            $label = $f['label'];
            if (preg_match(self::KEY, $f['key']) !== 1) {
                $out[] = "{$T} 「{$label}」의 저장 이름은 영문 소문자·숫자·밑줄만 쓸 수 있습니다";
            } elseif (str_starts_with($f['key'], 'sys_')) {
                $out[] = "{$T} 「{$label}」의 저장 이름은 sys_ 로 시작할 수 없습니다(시스템 변수)";
            }
            foreach ([$f['key'], ...($f['type'] === 'phone_verify' ? [$f['key'].'_verified'] : [])] as $k) {
                if (in_array($k, $made, true)) {
                    $out[] = "{$T}의 저장 이름 「{$k}」가 겹칩니다";
                }
                $made[] = $k;
            }
            if (! in_array($f['type'], self::TYPES, true)) {
                $out[] = "{$T} 「{$label}」의 종류 「{$f['type']}」를 알 수 없습니다";
            }
            if (mb_strlen($label) > $L['label']) {
                $out[] = "{$T} 「".mb_substr($label, 0, 20)."…」의 이름은 {$L['label']}자까지입니다";
            }
            if (count($f['options']) > $L['options']) {
                $out[] = "{$T} 「{$label}」의 보기는 {$L['options']}개까지입니다";
            }
            if (array_filter($f['options'], fn (string $o): bool => mb_strlen($o) > $L['option']) !== []) {
                $out[] = "{$T} 「{$label}」의 보기 하나는 {$L['option']}자까지입니다";
            }
            foreach ($f['options'] as $j => $o) {
                if (array_search($o, $f['options'], true) !== $j) {
                    $out[] = "{$T} 「{$label}」의 보기 「{$o}」가 겹칩니다";
                    break;
                }
            }
            $target = $f['visible']['target'] ?? null;
            if ($target !== null && in_array($target, $keys, true) && array_search($target, $keys, true) >= $i) {
                $out[] = "{$T} 「{$label}」의 보이는 조건은 앞 항목만 쓸 수 있습니다";
            }
        }
        if (count(array_filter($fields, fn (array $f): bool => $f['type'] === 'phone_verify')) > 1) {
            $out[] = "{$T}: 휴대폰 인증 항목은 하나만 둘 수 있습니다";
        }
        if (strlen((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $L['cfgBytes']) {
            $out[] = "{$T}: 입력 폼 설정이 ".($L['cfgBytes'] / 1024).'KB 를 넘습니다';
        }

        return $out;
    }

    /**
     * 공개를 막는 오류 — 저장은 되지만 고객에게 내보낼 수 없는 것
     *
     * @return list<string>
     */
    public static function publishErrors(mixed $cfg, string $title): array
    {
        $fields = self::fields(self::cfg($cfg));
        $out = [];
        if ($fields === []) {
            $out[] = "{$title}에 입력 항목이 없습니다";
        }
        foreach ($fields as $f) {
            if (in_array($f['type'], self::PICK_TYPES, true) && $f['options'] === []) {
                $out[] = "{$title} 「{$f['label']}」에 보기가 없습니다";
            }
        }

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : '';
    }
}
