<?php

namespace App\Support;

/**
 * 입력 폼 노드의 저장 · 공개 규칙 — 대화 실행 서비스 · 관리자 화면의 form.ts(formCfgErrors · formPublishErrors)와 같은 상한 · 문장.
 * 저장 규칙은 고쳐야만 돌 수 있는 것(이름 규칙 · 겹침 · 상한 · 크기 · 조건 순서), 공개 규칙은 만드는 중인 빈 것(항목 없음 · 보기 없음)이다.
 */
class FormRules
{
    public const LIMITS = [
        'fields' => 30, 'title' => 100, 'desc' => 500, 'label' => 40, 'hint' => 60, 'submitLabel' => 20, 'options' => 100, 'option' => 100, 'cfgBytes' => 60 * 1024,
        'value' => 500, 'values' => 50, 'valueBytes' => 16 * 1024, 'digits' => 30, 'address' => 200, 'tries' => 10, 'ttlMin' => 10, 'resendSec' => 300,
    ];

    public const TYPES = ['radio', 'select', 'text', 'number', 'date', 'time', 'phone_verify', 'bizno', 'consent', 'address'];

    private const PICK_TYPES = ['radio', 'select'];

    private const KEY = '/^[a-z][a-z0-9_]{0,40}$/';

    private const MASK_TYPES = ['name', 'phone', 'birth', 'email', 'address', 'card', 'account', 'bizno'];

    /** 항목 유형마다 고를 수 있는 마스킹 — form.ts MASKS_BY_TYPE 와 같다 */
    private const MASKS_BY_TYPE = ['text' => self::MASK_TYPES, 'number' => ['phone', 'birth', 'card', 'account', 'bizno'], 'date' => ['birth'], 'address' => ['address']];

    private const VERIFY_DEFAULTS = ['tries' => 3, 'ttlMin' => 3, 'resendSec' => 0];

    /** 정수 하나를 범위 안에서 읽는다(아니면 기본값) — form.ts 의 int 와 같다 */
    private static function int(mixed $v, int $min, int $max, int $fallback): int
    {
        $whole = is_int($v) || (is_float($v) && floor($v) === $v);

        return $whole && $v >= $min && $v <= $max ? (int) $v : $fallback;
    }

    /**
     * 항목 하나를 form.ts readField 와 같은 모양으로 읽는다
     *
     * @return array<string, mixed>
     */
    private static function field(array $f): array
    {
        $L = self::LIMITS;
        $v = is_array($f['visible'] ?? null) ? $f['visible'] : null;
        $labeled = is_array($f['choices'] ?? null);
        $choices = [];
        if ($labeled) {
            foreach ($f['choices'] as $c) {
                if (! is_array($c)) {
                    continue;
                }
                $value = self::str($c['value'] ?? '');
                $choices[] = ['value' => $value, 'label' => self::str($c['label'] ?? '') !== '' ? self::str($c['label']) : $value, 'parent' => self::str($c['parent'] ?? '')];
            }
        } else {
            foreach (is_array($f['options'] ?? null) ? array_values($f['options']) : [] as $o) {
                $choices[] = ['value' => self::str($o), 'label' => self::str($o), 'parent' => ''];
            }
        }
        $d = is_array($f['digits'] ?? null) ? $f['digits'] : null;
        $vf = is_array($f['verify'] ?? null) ? $f['verify'] : [];

        return [
            'key' => self::str($f['key'] ?? ''), 'label' => self::str($f['label'] ?? ''), 'type' => self::str($f['type'] ?? ''),
            'choices' => $choices, 'labeled' => $labeled, 'parent' => self::str($f['parent'] ?? ''),
            'visible' => $v && self::str($v['target'] ?? '') !== '' ? ['target' => self::str($v['target']), 'op' => self::str($v['op'] ?? '') ?: 'eq', 'values' => is_array($v['values'] ?? null) ? array_map(fn (mixed $x): string => self::str($x), $v['values']) : null] : null,
            'hint' => self::str($f['hint'] ?? ''),
            'maxLength' => self::int($f['maxLength'] ?? null, 1, $L['value'], $L['value']),
            'digits' => $d === null ? null : ['min' => self::int($d['min'] ?? null, 1, $L['digits'], 1), 'max' => self::int($d['max'] ?? null, 1, $L['digits'], $L['digits'])],
            'mask' => self::str($f['mask'] ?? ''), 'keepRaw' => ($f['keepRaw'] ?? false) === true,
            'columns' => self::int($f['columns'] ?? null, 1, 4, 0),
            'verify' => [
                'tries' => self::int($vf['tries'] ?? null, 1, $L['tries'], self::VERIFY_DEFAULTS['tries']),
                'ttlMin' => self::int($vf['ttlMin'] ?? null, 1, $L['ttlMin'], self::VERIFY_DEFAULTS['ttlMin']),
                'resendSec' => self::int($vf['resendSec'] ?? null, 0, $L['resendSec'], self::VERIFY_DEFAULTS['resendSec']),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function fields(array $c): array
    {
        return array_values(array_map(fn (array $f): array => self::field($f), array_filter(is_array($c['fields'] ?? null) ? $c['fields'] : [], 'is_array')));
    }

    /**
     * 항목이 저장 이름 말고도 만드는 변수 — form.ts derivedKeys 와 같다
     *
     * @return list<string>
     */
    private static function derivedKeys(array $f): array
    {
        $k = $f['key'];
        $out = [];
        if (in_array($f['type'], self::PICK_TYPES, true) && $f['labeled']) {
            $out[] = "{$k}_label";
        }
        if ($f['type'] === 'date') {
            $out[] = "{$k}_iso";
        }
        if ($f['type'] === 'address') {
            array_push($out, "{$k}_detail", "{$k}_zip");
        }
        if ($f['type'] === 'phone_verify') {
            $out[] = "{$k}_verified";
        }
        if ($f['mask'] !== '' && $f['keepRaw']) {
            $out[] = "{$k}_masked";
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
     * 저장을 막는 오류(노드 이름 $title 을 앞에 붙인 문장) — form.ts formCfgErrors 와 같은 차례 · 문장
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
        $raw = array_values(array_filter(is_array($c['fields'] ?? null) ? $c['fields'] : [], 'is_array'));
        $fields = self::fields($c);
        if (mb_strlen(self::str($c['title'] ?? '')) > $L['title']) {
            $out[] = "{$T}: 폼 제목은 {$L['title']}자까지입니다";
        }
        if (mb_strlen(self::str($c['desc'] ?? '')) > $L['desc']) {
            $out[] = "{$T}: 폼 안내 문구는 {$L['desc']}자까지입니다";
        }
        if (mb_strlen(self::str($c['submitLabel'] ?? '')) > $L['submitLabel']) {
            $out[] = "{$T}: 확인 버튼 문구는 {$L['submitLabel']}자까지입니다";
        }
        if (count($fields) > $L['fields']) {
            $out[] = "{$T}: 입력 항목은 {$L['fields']}개까지입니다";
        }
        $keys = array_column($fields, 'key');
        $made = [];
        foreach ($fields as $i => $f) {
            $r = $raw[$i];
            $label = $f['label'];
            if (preg_match(self::KEY, $f['key']) !== 1) {
                $out[] = "{$T} 「{$label}」의 저장 이름은 영문 소문자·숫자·밑줄만 쓸 수 있습니다";
            } elseif (str_starts_with($f['key'], 'sys_')) {
                $out[] = "{$T} 「{$label}」의 저장 이름은 sys_ 로 시작할 수 없습니다(시스템 변수)";
            }
            foreach ([$f['key'], ...self::derivedKeys($f)] as $k) {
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
            if (mb_strlen($f['hint']) > $L['hint']) {
                $out[] = "{$T} 「{$label}」의 흐린 안내는 {$L['hint']}자까지입니다";
            }
            $choices = $f['choices'];
            if (count($choices) > $L['options']) {
                $out[] = "{$T} 「{$label}」의 보기는 {$L['options']}개까지입니다";
            }
            if (array_filter($choices, fn (array $o): bool => mb_strlen($o['value']) > $L['option'] || mb_strlen($o['label']) > $L['option']) !== []) {
                $out[] = "{$T} 「{$label}」의 보기 하나는 {$L['option']}자까지입니다";
            }
            if (array_filter($choices, fn (array $o): bool => trim($o['value']) === '') !== []) {
                $out[] = "{$T} 「{$label}」에 저장값이 빈 보기가 있습니다";
            }
            $ids = array_map(fn (array $o): string => $o['parent'].'|'.$o['value'], $choices);
            foreach ($ids as $j => $id) {
                if (array_search($id, $ids, true) !== $j) {
                    $out[] = "{$T} 「{$label}」의 보기 「{$choices[$j]['value']}」가 겹칩니다";
                    break;
                }
            }
            if ($f['parent'] !== '') {
                $pi = array_search($f['parent'], $keys, true);
                $p = $pi === false ? null : $fields[$pi];
                if ($p === null || $pi >= $i || ! in_array($p['type'], self::PICK_TYPES, true)) {
                    $out[] = "{$T} 「{$label}」의 상위 항목은 앞에 있는 선택 항목만 쓸 수 있습니다";
                } else {
                    $parentValues = array_column($p['choices'], 'value');
                    $wrong = array_values(array_filter($choices, fn (array $o): bool => ! in_array($o['parent'], $parentValues, true)));
                    if ($wrong !== []) {
                        $out[] = "{$T} 「{$label}」의 보기 「{$wrong[0]['label']}」의 상위값 「{$wrong[0]['parent']}」가 「{$p['label']}」의 저장값에 없습니다";
                    }
                }
            } elseif (array_filter($choices, fn (array $o): bool => $o['parent'] !== '') !== []) {
                $out[] = "{$T} 「{$label}」의 보기에 상위값이 있는데 상위 항목을 고르지 않았습니다";
            }
            if (array_key_exists('columns', $r) && $f['columns'] === 0) {
                $out[] = "{$T} 「{$label}」의 버튼 배치는 한 줄에 1~4개입니다";
            }
            if (array_key_exists('maxLength', $r) && $r['maxLength'] !== $f['maxLength']) {
                $out[] = "{$T} 「{$label}」의 최대 글자 수는 1~{$L['value']}입니다";
            }
            if ($f['digits'] !== null) {
                $rd = $r['digits'];
                if ($f['digits']['min'] > $f['digits']['max'] || (array_key_exists('min', $rd) && $rd['min'] !== $f['digits']['min']) || (array_key_exists('max', $rd) && $rd['max'] !== $f['digits']['max'])) {
                    $out[] = "{$T} 「{$label}」의 자릿수는 1~{$L['digits']} 사이이고 최소가 최대보다 크지 않아야 합니다";
                }
            }
            if (array_key_exists('range', $r) && ! in_array($r['range'], ['future', 'any'], true)) {
                $out[] = "{$T} 「{$label}」의 날짜 범위는 「오늘부터」 · 「지난 날도」 중 하나여야 합니다";
            }
            if ($f['mask'] !== '' && ! in_array($f['mask'], self::MASKS_BY_TYPE[$f['type']] ?? [], true)) {
                $out[] = "{$T} 「{$label}」에는 「{$f['mask']}」 마스킹을 쓸 수 없습니다";
            }
            if ($f['keepRaw'] && $f['mask'] === '') {
                $out[] = "{$T} 「{$label}」은 마스킹을 고른 항목만 원본을 보관할 수 있습니다";
            }
            $vf = is_array($r['verify'] ?? null) ? $r['verify'] : [];
            foreach (['tries', 'ttlMin', 'resendSec'] as $vk) {
                if (array_key_exists($vk, $vf) && $vf[$vk] !== $f['verify'][$vk]) {
                    $out[] = "{$T} 「{$label}」의 인증 설정은 횟수 1~{$L['tries']} · 유효 시간 1~{$L['ttlMin']}분 · 다시 받기 간격 0~{$L['resendSec']}초입니다";
                    break;
                }
            }
            $target = $f['visible']['target'] ?? null;
            if ($target !== null && in_array($target, $keys, true) && array_search($target, $keys, true) >= $i) {
                $out[] = "{$T} 「{$label}」의 보이는 조건은 앞 항목만 쓸 수 있습니다";
            }
            if (($f['visible']['op'] ?? '') === 'in' && ($f['visible']['values'] ?? []) === []) {
                $out[] = "{$T} 「{$label}」의 보이는 조건에 값을 하나 이상 골라 주세요";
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
            if (in_array($f['type'], self::PICK_TYPES, true) && $f['choices'] === []) {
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
