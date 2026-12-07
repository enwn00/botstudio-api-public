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
        'checkInputs' => 20, 'checkMap' => 10, 'checkPath' => 100, 'checkText' => 200, 'checkTries' => 10, 'checkCalls' => 15, 'steps' => 5, 'stepTitle' => 40, 'stepDesc' => 200,
        'sourceInputs' => 10, 'sourcePath' => 100, 'remoteCalls' => 30, 'remoteRows' => 100, 'remoteText' => 100, 'remoteTtlMs' => 600_000, 'emptyText' => 60,
        'keep' => 10, 'keepValue' => 500, 'remoteDates' => 366, 'addressQuery' => 60, 'addressRows' => 20,
    ];

    public const TYPES = ['radio', 'select', 'checkbox', 'text', 'number', 'date', 'time', 'phone_verify', 'bizno', 'consent', 'address', 'list', 'idv'];

    /** 폼 안 목록의 데이터 출처 · 누르면 동작 — form.ts FORM_LIST_FROMS · FORM_LIST_TAPS 와 같다 */
    private const LIST_FROMS = ['manual', 'var', 'api'];

    private const LIST_TAPS = ['select', 'submit', 'next'];

    /** 본인인증 결과로 저장할 수 있는 값 — form.ts IDV_SAVES 와 같다 */
    private const IDV_SAVES = ['name', 'phone', 'birth'];

    private const PICK_TYPES = ['radio', 'select'];

    /** 폼 표시 방식 — form.ts FORM_DISPLAYS 와 같다 */
    public const DISPLAYS = ['card', 'sheet'];

    /** 시트가 열리는 방식 — form.ts FORM_OPENS 와 같다 */
    public const OPENS = ['button', 'auto'];

    /** 단계 검증이 고쳐 넣을 수 있는 항목 종류 — form.ts STEP_ADJUST_TYPES 와 같다 */
    private const STEP_ADJUST_TYPES = ['text', 'number'];

    /** API 로 고를 값을 불러올 수 있는 항목 — form.ts SOURCE_TYPES 와 같다 */
    private const SOURCE_TYPES = ['radio', 'select', 'date'];

    /** API 날짜의 받은 값 형식 — form.ts DATE_FORMATS 와 같다 */
    private const DATE_FORMATS = ['YYYY-MM-DD', 'YYYYMMDD', 'YYYY.MM.DD', 'YYYY/MM/DD'];

    private const KEY = '/^[a-z][a-z0-9_]{0,40}$/';

    private const MASK_TYPES = ['name', 'phone', 'birth', 'email', 'address', 'card', 'account', 'bizno'];

    /** 항목 유형마다 고를 수 있는 마스킹 — form.ts MASKS_BY_TYPE 와 같다 */
    private const MASKS_BY_TYPE = ['text' => self::MASK_TYPES, 'number' => ['phone', 'birth', 'card', 'account', 'bizno'], 'date' => ['birth'], 'address' => ['address']];

    private const VERIFY_DEFAULTS = ['tries' => 3, 'ttlMin' => 3, 'resendSec' => 0];

    /** 제출 시 검증의 기본값 — form.ts CHECK_DEFAULTS 와 같다 */
    private const CHECK_DEFAULTS = ['maxTries' => 5, 'failText' => '입력한 내용을 확인하지 못했어요. 다시 확인해 주세요.'];

    /** 응답 경로 — 점으로 이은 영문 · 숫자 · 밑줄 · 하이픈(form.ts CHECK_PATH_RE) */
    private const CHECK_PATH = '/^[A-Za-z0-9_-]+(\\.[A-Za-z0-9_-]+)*$/';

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
        $source = self::source($f['source'] ?? null);
        $labeled = $source !== null || is_array($f['choices'] ?? null);
        $choices = [];
        if ($source !== null) {
            // 보기를 API 로 불러오는 항목 — 직접 적은 보기는 읽지 않는다
        } elseif (is_array($f['choices'] ?? null)) {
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
            'min' => self::int($f['min'] ?? null, 0, $L['options'], 0), 'max' => self::int($f['max'] ?? null, 1, $L['options'], 0),
            'verify' => [
                'tries' => self::int($vf['tries'] ?? null, 1, $L['tries'], self::VERIFY_DEFAULTS['tries']),
                'ttlMin' => self::int($vf['ttlMin'] ?? null, 1, $L['ttlMin'], self::VERIFY_DEFAULTS['ttlMin']),
                'resendSec' => self::int($vf['resendSec'] ?? null, 0, $L['resendSec'], self::VERIFY_DEFAULTS['resendSec']),
            ],
            'source' => $source,
            'search' => self::search($f['search'] ?? null),
            'list' => self::listCfg($f['list'] ?? null),
            'idv' => self::idvCfg($f['idv'] ?? null),
        ];
    }

    /**
     * 폼 안 목록 설정을 form.ts readList 와 같은 모양으로 — 객체가 아니면 없음. 칸 · 틀 · 줄은 ListRules 가 본다
     *
     * @return array{from: string, var: string, keys: list<string>, value: string, label: string, emptyText: string, keep: list<array{field: string, key: string}>, tap: string}|null
     */
    private static function listCfg(mixed $v): ?array
    {
        if (! is_array($v) || array_is_list($v) && $v !== []) {
            return null;
        }
        $fields = is_array($v['fields'] ?? null) ? array_values($v['fields']) : [];

        return [
            'from' => in_array($v['from'] ?? null, self::LIST_FROMS, true) ? $v['from'] : 'manual',
            'var' => self::str($v['var'] ?? ''),
            'keys' => array_map(fn (mixed $f): string => self::str(is_array($f) ? ($f['key'] ?? '') : ''), $fields),
            'value' => self::str($v['value'] ?? ''), 'label' => self::str($v['label'] ?? ''), 'emptyText' => self::str($v['emptyText'] ?? ''),
            'keep' => array_map(fn (mixed $m): array => ['field' => self::str(is_array($m) ? ($m['field'] ?? '') : ''), 'key' => self::str(is_array($m) ? ($m['key'] ?? '') : '')], is_array($v['keep'] ?? null) ? array_values($v['keep']) : []),
            'tap' => in_array($v['tap'] ?? null, self::LIST_TAPS, true) ? $v['tap'] : 'select',
        ];
    }

    /**
     * 본인인증 설정을 form.ts readIdv 와 같은 모양으로 — 객체가 아니면 없음
     *
     * @return array{button: string, save: array{name: string, phone: string, birth: string}}|null
     */
    private static function idvCfg(mixed $v): ?array
    {
        if (! is_array($v) || array_is_list($v) && $v !== []) {
            return null;
        }
        $save = is_array($v['save'] ?? null) ? $v['save'] : [];

        return ['button' => self::str($v['button'] ?? ''), 'save' => ['name' => self::str($save['name'] ?? ''), 'phone' => self::str($save['phone'] ?? ''), 'birth' => self::str($save['birth'] ?? '')]];
    }

    /**
     * 폼 안 목록 항목의 저장 규칙 — form.ts listFieldErrors 와 같은 차례 · 문장
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $r
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $c
     * @return list<string>
     */
    private static function listFieldErrors(array $f, array $r, int $i, array $fields, array $c, string $T): array
    {
        $L = self::LIMITS;
        $label = $f['label'];
        if ($f['type'] !== 'list') {
            return ["{$T} 「{$label}」은 목록 항목만 목록 설정을 쓸 수 있습니다"];
        }
        $o = $r['list'] ?? null;
        $k = $f['list'];
        if (! is_array($o) || $k === null) {
            return ["{$T} 「{$label}」의 목록 설정이 없습니다"];
        }
        $out = [];
        $from = $o['from'] ?? null;
        if (! in_array($from, self::LIST_FROMS, true)) {
            $out[] = "{$T} 「{$label}」의 목록 데이터는 직접 입력 · 목록 변수 · API 중 하나여야 합니다";
        }
        $rows = is_array($o['rows'] ?? null) ? array_values($o['rows']) : [];
        if ($from === 'manual' && (count($rows) < 1 || count($rows) > 20)) {
            $out[] = "{$T} 「{$label}」의 직접 입력 항목은 1~20개입니다";
        }
        if ($from === 'var' && preg_match(self::KEY, $k['var']) !== 1) {
            $out[] = "{$T} 「{$label}」의 목록 변수를 골라 주세요";
        }
        if ($from === 'api') {
            $s = $f['source'];
            if ($s === null) {
                $out[] = "{$T} 「{$label}」의 API 도구를 골라 주세요";
            } else {
                if ($s['value'] !== '' || $s['label'] !== '' || $s['keep'] !== []) {
                    $out[] = "{$T} 「{$label}」은 목록 설정에서 저장값 · 표시값 · 함께 저장할 값을 고릅니다";
                }
                // 도구 · 입력 · 목록 경로 · 성공 조건 · 0건 문구는 선택지 API 와 같은 문장(저장값 경로는 칸이 맡으므로 빈 값을 채워 본다)
                $as = ['type' => 'select', 'source' => ['value' => $s['value'] !== '' ? $s['value'] : 'value', 'label' => '', 'keep' => []] + $s] + $f;
                array_push($out, ...array_values(array_filter(self::sourceErrors($as, $i, $fields, $T), fn (string $e): bool => ! str_contains($e, '선택 · 날짜 항목만'))));
            }
        }
        // 빈 틀은 목록 노드와 같은 판정(html 칸이 문자열인데 비어 있으면 막는다 — 칸이 없는 옛 설정은 옛 모양으로 그린다)
        if (is_string($o['html'] ?? null) && trim($o['html']) === '') {
            $out[] = "{$T} 「{$label}」의 목록 항목 HTML 이 비어 있습니다. 설정 창에서 [기본 틀 넣기]를 눌러 주세요";
        }
        // 목록 노드 문장 — 출처 · 줄 수 · 0건 문구는 위에서 따로 본다
        $node = $o;
        $node['from'] = $from === 'manual' ? 'manual' : 'var';
        $node['html'] = self::str($o['html'] ?? '');
        $node['emptyText'] = '';
        if ($from === 'manual') {
            $node['rows'] = $rows;
        } else {
            unset($node['rows']);
        }
        foreach (ListRules::errors($node, '') as $e) {
            if (! str_contains($e, '직접 입력 항목은')) {
                $out[] = "{$T} 「{$label}」의 목록{$e}";
            }
        }
        $keys = $k['keys'];
        if ($k['value'] === '' || ! in_array($k['value'], $keys, true)) {
            $out[] = "{$T} 「{$label}」의 저장값 칸을 골라 주세요";
        }
        if ($k['label'] !== '' && ! in_array($k['label'], $keys, true)) {
            $out[] = "{$T} 「{$label}」의 표시값 칸 「{$k['label']}」이 목록 칸에 없습니다";
        }
        if (count($k['keep']) > $L['keep']) {
            $out[] = "{$T} 「{$label}」에서 함께 저장할 값은 {$L['keep']}개까지입니다";
        }
        foreach ($k['keep'] as $x) {
            if (! in_array($x['field'], $keys, true)) {
                $out[] = "{$T} 「{$label}」에서 함께 저장할 칸 「{$x['field']}」이 목록 칸에 없습니다";
            }
            if (preg_match(self::KEY, $x['key']) !== 1 || str_starts_with($x['key'], 'sys_')) {
                $out[] = "{$T} 「{$label}」에서 함께 저장할 이름 「{$x['key']}」은 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄이어야 합니다(sys_ 제외)";
            }
        }
        $steps = self::steps($c);
        if (! in_array($o['tap'] ?? null, self::LIST_TAPS, true)) {
            $out[] = "{$T} 「{$label}」의 누르면 동작을 골라 주세요";
        } elseif ($k['tap'] === 'next' && $steps === []) {
            $out[] = "{$T} 「{$label}」의 「누르면 다음 단계」는 단계가 있는 전체 화면 시트에서만 쓸 수 있습니다";
        } elseif ($k['tap'] === 'submit' && ($c['display'] ?? null) === 'sheet') {
            $out[] = "{$T} 「{$label}」의 「누르면 이동」은 카드에서만 쓸 수 있습니다";
        } elseif ($k['tap'] === 'next') {
            $at = self::stepOf($steps, $fields);
            $mine = $at[$f['key']] ?? null;
            $same = array_values(array_filter($fields, fn (array $x): bool => ($at[$x['key']] ?? null) === $mine));
            if (end($same)['key'] !== $f['key']) {
                $out[] = "{$T} 「{$label}」의 「누르면 다음 단계」 목록은 그 단계의 마지막 항목이어야 합니다";
            }
        }
        if (mb_strlen($k['emptyText']) > $L['emptyText']) {
            $out[] = "{$T} 「{$label}」의 0건 문구는 {$L['emptyText']}자까지입니다";
        }

        return $out;
    }

    /**
     * 본인인증 항목의 저장 규칙 — form.ts idvErrors 와 같은 차례 · 문장. 한 폼에 하나 · 인증번호 항목과 함께 둘 수 없음은 폼 전체에서 본다
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $r
     * @return list<string>
     */
    private static function idvErrors(array $f, array $r, string $T): array
    {
        $label = $f['label'];
        if ($f['type'] !== 'idv') {
            return ["{$T} 「{$label}」은 본인인증 항목만 본인인증 설정을 쓸 수 있습니다"];
        }
        $v = $f['idv'];
        if ($v === null) {
            return ["{$T} 「{$label}」의 본인인증 설정이 없습니다"];
        }
        $out = [];
        if (trim($v['button']) === '' || mb_strlen($v['button']) > 20) {
            $out[] = "{$T} 「{$label}」의 버튼 문구는 1~20자입니다";
        }
        foreach (self::IDV_SAVES as $k) {
            $name = $v['save'][$k];
            if ($name !== '' && (preg_match(self::KEY, $name) !== 1 || str_starts_with($name, 'sys_'))) {
                $out[] = "{$T} 「{$label}」의 결과 저장 이름 「{$name}」은 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄이어야 합니다(sys_ 제외)";
            }
        }
        if (array_key_exists('mask', $r) || array_key_exists('keepRaw', $r)) {
            $out[] = "{$T} 「{$label}」의 결과는 늘 가린 값으로 저장합니다";
        }

        return $out;
    }

    /**
     * 주소 찾기 설정을 form.ts readSearch 와 같은 모양으로 — 객체가 아니면 없음(도구를 비워도 있음)
     *
     * @return array{tool: string, input: string, list: string, road: string, zip: string, sub: string, ok: array{path: string, value: string}|null}|null
     */
    private static function search(mixed $v): ?array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v))) {
            return null;
        }

        return [
            'tool' => self::str($v['tool'] ?? ''), 'input' => self::str($v['input'] ?? ''), 'list' => self::str($v['list'] ?? ''),
            'road' => self::str($v['road'] ?? ''), 'zip' => self::str($v['zip'] ?? ''), 'sub' => self::str($v['sub'] ?? ''),
            'ok' => self::ok($v['ok'] ?? null),
        ];
    }

    /**
     * 주소 찾기의 저장 규칙 — form.ts searchErrors 와 같은 차례 · 문장
     *
     * @return list<string>
     */
    private static function searchErrors(array $f, string $T): array
    {
        $L = self::LIMITS;
        $k = $f['search'];
        $label = $f['label'];
        $out = [];
        if ($f['type'] !== 'address') {
            $out[] = "{$T} 「{$label}」은 주소 항목만 주소 찾기를 쓸 수 있습니다";
        }
        if ($k['tool'] === '') {
            $out[] = "{$T} 「{$label}」의 주소 찾기 도구를 골라 주세요";
        }
        if ($k['input'] === '' || mb_strlen($k['input']) > $L['sourcePath']) {
            $out[] = "{$T} 「{$label}」의 주소 찾기 검색어를 넣을 도구 입력을 골라 주세요";
        }
        $bad = fn (string $p): bool => $p !== '' && (mb_strlen($p) > $L['sourcePath'] || preg_match(self::CHECK_PATH, $p) !== 1);
        if ($k['road'] === '' || array_filter([$k['list'], $k['road'], $k['zip'], $k['sub'], $k['ok']['path'] ?? ''], $bad) !== []) {
            $out[] = "{$T} 「{$label}」의 주소 찾기 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 {$L['sourcePath']}자까지입니다(예: results.road)";
        }
        if ($k['ok'] !== null && $k['ok']['value'] === '') {
            $out[] = "{$T} 「{$label}」의 주소 찾기 성공 조건 값을 적어 주세요(경로를 비우면 2xx 이고 목록이 배열이면 성공)";
        }
        if ($k['ok'] !== null && mb_strlen($k['ok']['value']) > $L['sourcePath']) {
            $out[] = "{$T} 「{$label}」의 주소 찾기 성공 조건 값은 {$L['sourcePath']}자까지입니다";
        }

        return $out;
    }

    /**
     * 선택지를 API 로 불러오는 설정을 form.ts readSource 와 같은 모양으로 — 객체가 아니면 없음(도구를 비워도 있음)
     *
     * @return array{tool: string, inputs: array<string, string>, list: string, value: string, label: string, emptyText: string, ok: array{path: string, value: string}|null, keep: list<array{path: string, key: string}>, dateFormat: string}|null
     */
    private static function source(mixed $v): ?array
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v))) {
            return null;
        }
        $inputs = is_array($v['inputs'] ?? null) && ($v['inputs'] === [] || ! array_is_list($v['inputs'])) ? $v['inputs'] : [];

        return [
            'tool' => self::str($v['tool'] ?? ''),
            'inputs' => array_filter(array_map(fn (mixed $x): string => self::str($x), $inputs), fn (string $x): bool => $x !== ''),
            'list' => self::str($v['list'] ?? ''), 'value' => self::str($v['value'] ?? ''), 'label' => self::str($v['label'] ?? ''), 'emptyText' => self::str($v['emptyText'] ?? ''),
            'ok' => self::ok($v['ok'] ?? null),
            'keep' => array_map(fn (mixed $m): array => [
                'path' => self::str(is_array($m) ? ($m['path'] ?? '') : ''), 'key' => self::str(is_array($m) ? ($m['key'] ?? '') : ''),
            ], is_array($v['keep'] ?? null) && array_is_list($v['keep']) ? $v['keep'] : []),
            'dateFormat' => self::str($v['dateFormat'] ?? ''),
        ];
    }

    /**
     * 성공 조건 — 경로 · 값이 둘 다 비면 없음(form.ts readOk 와 같다)
     *
     * @return array{path: string, value: string}|null
     */
    private static function ok(mixed $v): ?array
    {
        $o = is_array($v) && ($v === [] || ! array_is_list($v)) ? $v : [];
        $path = self::str($o['path'] ?? '');
        $value = self::str($o['value'] ?? '');

        return $path !== '' || $value !== '' ? ['path' => $path, 'value' => $value] : null;
    }

    /**
     * 선택지 API 의 「함께 저장할 값」 이름 중 이름 규칙에 맞는 것 — 겹침 검사에 넣는다(form.ts 와 같다)
     *
     * @return list<string>
     */
    private static function keepKeys(array $f): array
    {
        $names = match (true) {
            $f['type'] === 'list' => array_column($f['list']['keep'] ?? [], 'key'),
            $f['type'] === 'idv' => array_values(array_filter($f['idv']['save'] ?? [], fn (string $k): bool => $k !== '')),
            default => array_column($f['source']['keep'] ?? [], 'key'),
        };

        return array_values(array_filter($names, fn (string $k): bool => $k !== '' && preg_match(self::KEY, $k) === 1 && ! str_starts_with($k, 'sys_')));
    }

    /**
     * 선택지 API 의 저장 규칙 — form.ts sourceErrors 와 같은 차례 · 문장. 도구가 봇에 있는지 · 필수 입력은 문제 탭(rules.ts)이 본다
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<string>
     */
    private static function sourceErrors(array $f, int $i, array $fields, string $T): array
    {
        $L = self::LIMITS;
        $k = $f['source'];
        $label = $f['label'];
        $out = [];
        $keys = array_column($fields, 'key');
        $at = fn (string $v): int|false => array_search($v, $keys, true);
        if (! in_array($f['type'], self::SOURCE_TYPES, true)) {
            $out[] = "{$T} 「{$label}」은 선택 · 날짜 항목만 API 로 불러올 수 있습니다";
        }
        if ($k['tool'] === '') {
            $out[] = "{$T} 「{$label}」의 API 도구를 골라 주세요";
        }
        $inputs = array_values($k['inputs']);
        if (count($inputs) > $L['sourceInputs'] || array_filter($inputs, fn (string $v): bool => preg_match(self::KEY, $v) !== 1) !== []) {
            $out[] = "{$T} 「{$label}」의 API 입력은 {$L['sourceInputs']}개까지이고 항목 · 변수 이름만 넣을 수 있습니다";
        }
        if (array_filter($inputs, fn (string $v): bool => $at($v) !== false && $at($v) >= $i) !== []) {
            $out[] = "{$T} 「{$label}」의 API 입력은 앞에 있는 항목만 쓸 수 있습니다";
        }
        $hidden = function (string $v) use ($at, $fields, $i): bool {
            $j = $at($v);
            if ($j === false || $j >= $i) {
                return false;
            }
            $x = $fields[$j];

            return $x['mask'] !== '' || $x['type'] === 'phone_verify' || $x['type'] === 'bizno';
        };
        if (array_filter($inputs, $hidden) !== []) {
            $out[] = "{$T} 「{$label}」의 API 입력에는 가리는 항목을 쓸 수 없습니다";
        }
        $pi = $f['parent'] !== '' ? $at($f['parent']) : false;
        if ($pi !== false && ! in_array($f['parent'], $inputs, true)) {
            $out[] = "{$T} 「{$label}」은 상위 항목 「{$fields[$pi]['label']}」을 API 입력에 넣어야 합니다";
        }
        $bad = fn (string $p): bool => $p !== '' && (mb_strlen($p) > $L['sourcePath'] || preg_match(self::CHECK_PATH, $p) !== 1);
        $paths = [$k['list'], $k['value'], $k['label'], $k['ok']['path'] ?? '', ...array_column($k['keep'], 'path')];
        if ($k['value'] === '' || array_filter($paths, $bad) !== []) {
            $out[] = "{$T} 「{$label}」의 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 {$L['sourcePath']}자까지입니다(예: data.items)";
        }
        if (mb_strlen($k['emptyText']) > $L['emptyText']) {
            $out[] = "{$T} 「{$label}」의 0건 문구는 {$L['emptyText']}자까지입니다";
        }
        if ($k['ok'] !== null && $k['ok']['value'] === '') {
            $out[] = "{$T} 「{$label}」의 성공 조건 값을 적어 주세요(경로를 비우면 2xx 이고 목록이 배열이면 성공)";
        }
        if ($k['ok'] !== null && mb_strlen($k['ok']['value']) > $L['sourcePath']) {
            $out[] = "{$T} 「{$label}」의 성공 조건 값은 {$L['sourcePath']}자까지입니다";
        }
        if (count($k['keep']) > $L['keep']) {
            $out[] = "{$T} 「{$label}」에서 함께 저장할 값은 {$L['keep']}개까지입니다";
        }
        foreach ($k['keep'] as $x) {
            if ($x['path'] === '') {
                $out[] = "{$T} 「{$label}」에서 함께 저장할 값 「{$x['key']}」의 경로가 비어 있습니다";
            }
            if (preg_match(self::KEY, $x['key']) !== 1 || str_starts_with($x['key'], 'sys_')) {
                $out[] = "{$T} 「{$label}」에서 함께 저장할 이름 「{$x['key']}」은 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄이어야 합니다(sys_ 제외)";
            }
        }
        if ($f['type'] === 'date' && $k['dateFormat'] !== '' && ! in_array($k['dateFormat'], self::DATE_FORMATS, true)) {
            $out[] = "{$T} 「{$label}」의 날짜 형식은 ".implode(' · ', self::DATE_FORMATS).' 중 하나여야 합니다';
        }

        return $out;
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
        if ($f['type'] === 'checkbox') {
            array_push($out, "{$k}_label", "{$k}_count");
        }
        if ($f['type'] === 'date') {
            $out[] = "{$k}_iso";
        }
        if ($f['type'] === 'address') {
            array_push($out, "{$k}_detail", "{$k}_zip");
        }
        if ($f['type'] === 'list') {
            $out[] = "{$k}_label";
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
        if (array_key_exists('display', $c) && ! in_array($c['display'], self::DISPLAYS, true)) {
            $out[] = "{$T}: 표시 방식은 「카드」 · 「전체 화면 시트」 중 하나여야 합니다";
        }
        if (array_key_exists('open', $c) && ! in_array($c['open'], self::OPENS, true)) {
            $out[] = "{$T}: 열리는 방식은 「버튼을 누르면」 · 「바로」 중 하나여야 합니다";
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
            foreach ([$f['key'], ...self::derivedKeys($f), ...self::keepKeys($f)] as $k) {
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
                } elseif ($p['source'] === null) {
                    // 상위가 API 로 불러오는 항목이면 상위값을 미리 알 수 없어 보지 않는다
                    $parentValues = array_column($p['choices'], 'value');
                    $wrong = array_values(array_filter($choices, fn (array $o): bool => ! in_array($o['parent'], $parentValues, true)));
                    if ($wrong !== []) {
                        $out[] = "{$T} 「{$label}」의 보기 「{$wrong[0]['label']}」의 상위값 「{$wrong[0]['parent']}」가 「{$p['label']}」의 저장값에 없습니다";
                    }
                }
            } elseif (array_filter($choices, fn (array $o): bool => $o['parent'] !== '') !== []) {
                $out[] = "{$T} 「{$label}」의 보기에 상위값이 있는데 상위 항목을 고르지 않았습니다";
            }
            if ($f['type'] === 'checkbox') {
                array_push($out, ...self::multiErrors($f, $r, $T));
            }
            if ($f['type'] === 'list' || array_key_exists('list', $r)) {
                array_push($out, ...self::listFieldErrors($f, $r, $i, $fields, $c, $T));
            }
            if ($f['type'] !== 'list' && $f['source'] !== null) {
                array_push($out, ...self::sourceErrors($f, $i, $fields, $T));
            }
            if ($f['type'] === 'idv' || array_key_exists('idv', $r)) {
                array_push($out, ...self::idvErrors($f, $r, $T));
            }
            if ($f['search'] !== null) {
                array_push($out, ...self::searchErrors($f, $T));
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
            if ($f['type'] !== 'idv' && $f['mask'] !== '' && ! in_array($f['mask'], self::MASKS_BY_TYPE[$f['type']] ?? [], true)) {
                $out[] = "{$T} 「{$label}」에는 「{$f['mask']}」 마스킹을 쓸 수 없습니다";
            }
            if ($f['type'] !== 'idv' && $f['keepRaw'] && $f['mask'] === '') {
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
        if (count(array_filter($fields, fn (array $f): bool => $f['type'] === 'list' && ($f['list']['tap'] ?? '') === 'submit')) > 1) {
            $out[] = "{$T}: 「누르면 이동」 목록 항목은 하나만 둘 수 있습니다";
        }
        $idvCount = count(array_filter($fields, fn (array $f): bool => $f['type'] === 'idv'));
        if ($idvCount > 1) {
            $out[] = "{$T}: 휴대폰 본인인증 항목은 하나만 둘 수 있습니다";
        }
        if ($idvCount > 0 && array_filter($fields, fn (array $f): bool => $f['type'] === 'phone_verify') !== []) {
            $out[] = "{$T}: 휴대폰 본인인증과 휴대폰 인증번호 항목은 한 폼에 함께 둘 수 없습니다";
        }
        array_push($out, ...self::checkErrors($c['check'] ?? null, array_key_exists('check', $c), $keys, $made, $T));
        array_push($out, ...self::stepErrors($c, $fields, $made, $T));
        if (strlen((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $L['cfgBytes']) {
            $out[] = "{$T}: 입력 폼 설정이 ".($L['cfgBytes'] / 1024).'KB 를 넘습니다';
        }

        return $out;
    }

    /**
     * 제출 시 검증의 저장 규칙 — form.ts checkErrors 와 같은 차례 · 문장. 도구가 있는지 · 필수 입력은 문제 탭(rules.ts)이 본다
     *
     * 단계 검증도 같은 규칙이다 — $W 를 「{n}단계 검증」으로, $skipMap 은 받을 값이 폼 항목이면 겹침을 보지 않을 이름(stepErrors 가 따로 본다), $fieldIn 은 실패 문구를 보일 수 있는 항목
     *
     * @param  list<string>  $keys  항목 저장 이름
     * @param  list<string>  $made  항목이 만드는 이름 전부(파생 이름 포함) — 받을 변수 이름을 더해 돌려준다
     * @param  list<string>  $skipMap
     * @param  list<string>|null  $fieldIn
     * @return list<string>
     */
    private static function checkErrors(mixed $r, bool $given, array $keys, array &$made, string $T, string $W = '제출 시 검증', array $skipMap = [], ?array $fieldIn = null): array
    {
        $L = self::LIMITS;
        if (! $given || $r === null) {
            return [];
        }
        if (! is_array($r) || ($r !== [] && array_is_list($r))) {
            return ["{$T}: {$W} 설정의 모양이 맞지 않습니다"];
        }
        if (self::str($r['tool'] ?? '') === '') {
            return [];
        }
        $obj = fn (mixed $x): array => is_array($x) && ($x === [] || ! array_is_list($x)) ? $x : [];
        $out = [];
        $inputs = array_filter(array_map(fn (mixed $x): string => self::str($x), $obj($r['inputs'] ?? null)), fn (string $x): bool => $x !== '');
        $pass = $obj($r['pass'] ?? null);
        $passPath = self::str($pass['path'] ?? '');
        $passValue = self::str($pass['value'] ?? '');
        $messagePath = self::str($r['messagePath'] ?? '');
        $failText = self::str($r['failText'] ?? '') ?: self::CHECK_DEFAULTS['failText'];
        $map = array_map(fn (mixed $m): array => ['path' => self::str($obj($m)['path'] ?? ''), 'key' => self::str($obj($m)['key'] ?? '')], is_array($r['map'] ?? null) ? array_values($r['map']) : []);
        $maxTries = self::int($r['maxTries'] ?? null, 1, $L['checkTries'], self::CHECK_DEFAULTS['maxTries']);
        $field = self::str($r['field'] ?? '');

        if (count($inputs) > $L['checkInputs']) {
            $out[] = "{$T}: {$W}의 입력은 {$L['checkInputs']}개까지입니다";
        }
        if (array_filter($inputs, fn (string $v): bool => preg_match(self::KEY, $v) !== 1) !== []) {
            $out[] = "{$T}: {$W}의 입력에는 항목 · 변수 이름만 넣을 수 있습니다";
        }
        $paths = array_filter([$passPath, $messagePath, ...array_column($map, 'path')], fn (string $p): bool => $p !== '');
        if (array_filter($paths, fn (string $p): bool => mb_strlen($p) > $L['checkPath'] || preg_match(self::CHECK_PATH, $p) !== 1) !== []) {
            $out[] = "{$T}: {$W}의 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 {$L['checkPath']}자까지입니다(예: result.code)";
        }
        if ($passPath !== '' && $passValue === '') {
            $out[] = "{$T}: {$W}의 통과 값을 적어 주세요(경로를 비우면 2xx 응답이면 통과)";
        }
        if (mb_strlen($passValue) > $L['checkPath']) {
            $out[] = "{$T}: {$W}의 통과 값은 {$L['checkPath']}자까지입니다";
        }
        if (mb_strlen($failText) > $L['checkText']) {
            $out[] = "{$T}: {$W}의 실패 문구는 {$L['checkText']}자까지입니다";
        }
        if (count($map) > $L['checkMap']) {
            $out[] = "{$T}: {$W}에서 받을 변수는 {$L['checkMap']}개까지입니다";
        }
        foreach ($map as $m) {
            if ($m['path'] === '') {
                $out[] = "{$T}: {$W}에서 받을 변수 「{$m['key']}」의 응답 경로가 비어 있습니다";
            }
            if (preg_match(self::KEY, $m['key']) !== 1 || str_starts_with($m['key'], 'sys_')) {
                $out[] = "{$T}: {$W}에서 받을 변수 이름 「{$m['key']}」은 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄이어야 합니다(sys_ 제외)";
            } elseif (in_array($m['key'], $skipMap, true)) {
                continue;
            } elseif (in_array($m['key'], $made, true)) {
                $out[] = "{$T}의 저장 이름 「{$m['key']}」가 겹칩니다";
            }
            $made[] = $m['key'];
        }
        if (array_key_exists('maxTries', $r) && $r['maxTries'] !== $maxTries) {
            $out[] = "{$T}: {$W}의 실패 횟수는 1~{$L['checkTries']}번입니다";
        }
        if ($field !== '' && ! in_array($field, $fieldIn ?? $keys, true)) {
            $out[] = "{$T}: {$W}의 실패 문구를 보일 항목 「{$field}」이 이 폼에 없습니다";
        }

        return $out;
    }

    /**
     * 단계 목록 — 객체인 줄만 5개까지(form.ts readSteps 와 같다)
     *
     * @return list<array{title: string, desc: string, keys: list<string>, check: mixed, hasCheck: bool}>
     */
    private static function steps(array $c): array
    {
        if (($c['display'] ?? null) !== 'sheet' || ! is_array($c['steps'] ?? null)) {
            return [];
        }
        $rows = array_values(array_filter($c['steps'], fn (mixed $x): bool => is_array($x) && ($x === [] || ! array_is_list($x))));

        return array_map(fn (array $o): array => [
            'title' => self::str($o['title'] ?? ''),
            'desc' => self::str($o['desc'] ?? ''),
            'keys' => array_values(array_filter(array_map(fn (mixed $k): string => self::str($k), is_array($o['keys'] ?? null) ? array_values($o['keys']) : []), fn (string $k): bool => $k !== '')),
            'check' => $o['check'] ?? null,
            'hasCheck' => array_key_exists('check', $o),
        ], array_slice($rows, 0, self::LIMITS['steps']));
    }

    /**
     * 항목 저장 이름 → 단계 번호(0부터). 어느 단계에도 없는 항목은 마지막 단계 — form.ts stepOfKeys 와 같다
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, int>
     */
    private static function stepOf(array $steps, array $fields): array
    {
        $at = [];
        if ($steps === []) {
            return $at;
        }
        foreach ($steps as $i => $st) {
            foreach ($st['keys'] as $k) {
                $at[$k] ??= $i;
            }
        }
        foreach ($fields as $f) {
            $at[$f['key']] ??= count($steps) - 1;
        }

        return $at;
    }

    /**
     * 단계 정의의 저장 규칙 — form.ts stepErrors 와 같은 차례 · 문장
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $made
     * @return list<string>
     */
    private static function stepErrors(array $c, array $fields, array &$made, string $T): array
    {
        $L = self::LIMITS;
        $out = [];
        if (! array_key_exists('steps', $c) || $c['steps'] === null) {
            return $out;
        }
        $raw = $c['steps'];
        $isObj = fn (mixed $x): bool => is_array($x) && ($x === [] || ! array_is_list($x));
        if (! is_array($raw) || ($raw !== [] && ! array_is_list($raw)) || array_filter($raw, fn (mixed $x): bool => ! $isObj($x)) !== []) {
            return ["{$T}: 단계 목록의 모양이 맞지 않습니다"];
        }
        if ($raw === []) {
            return $out;
        }
        if (($c['display'] ?? null) !== 'sheet') {
            return ["{$T}: 단계는 전체 화면 시트에서만 쓸 수 있습니다"];
        }
        if (count($raw) > $L['steps']) {
            $out[] = "{$T}: 단계는 {$L['steps']}개까지입니다";
        }
        $steps = self::steps($c);
        $keys = array_column($fields, 'key');
        foreach ($steps as $i => $st) {
            $n = $i + 1;
            if (mb_strlen($st['title']) > $L['stepTitle']) {
                $out[] = "{$T}: {$n}단계 제목은 {$L['stepTitle']}자까지입니다";
            }
            if (mb_strlen($st['desc']) > $L['stepDesc']) {
                $out[] = "{$T}: {$n}단계 안내는 {$L['stepDesc']}자까지입니다";
            }
            foreach ($st['keys'] as $k) {
                if (! in_array($k, $keys, true)) {
                    $out[] = "{$T}: {$n}단계의 항목 「{$k}」가 이 폼에 없습니다";
                }
            }
            $at = array_values(array_map(fn (string $k): int|false => array_search($k, $keys, true), array_filter($st['keys'], fn (string $k): bool => in_array($k, $keys, true))));
            foreach ($at as $j => $x) {
                if ($j > 0 && $x <= $at[$j - 1]) {
                    $out[] = "{$T}: {$n}단계의 항목 차례가 폼 항목 차례와 다릅니다";
                    break;
                }
            }
        }
        foreach ($fields as $f) {
            if (count(array_filter($steps, fn (array $st): bool => in_array($f['key'], $st['keys'], true))) > 1) {
                $out[] = "{$T} 「{$f['label']}」이 두 단계에 들어 있습니다";
            }
        }
        $stepOf = self::stepOf($steps, $fields);
        foreach ($fields as $f) {
            $mine = $stepOf[$f['key']];
            if ($f['parent'] !== '' && isset($stepOf[$f['parent']]) && $stepOf[$f['parent']] > $mine) {
                $out[] = "{$T} 「{$f['label']}」의 상위 항목은 같거나 앞 단계여야 합니다";
            }
            $target = $f['visible']['target'] ?? null;
            if (is_string($target) && isset($stepOf[$target]) && $stepOf[$target] > $mine) {
                $out[] = "{$T} 「{$f['label']}」의 보이는 조건은 같거나 앞 단계 항목만 쓸 수 있습니다";
            }
        }
        foreach ($steps as $i => $st) {
            $n = $i + 1;
            $W = "{$n}단계 검증";
            $mineKeys = array_values(array_filter($keys, fn (string $k): bool => ($stepOf[$k] ?? -1) === $i));
            array_push($out, ...self::checkErrors($st['check'], $st['hasCheck'], $keys, $made, $T, $W, $keys, $mineKeys));
            $r = $st['check'];
            if (! is_array($r) || ($r !== [] && array_is_list($r)) || self::str($r['tool'] ?? '') === '') {
                continue;
            }
            $inputs = is_array($r['inputs'] ?? null) && ($r['inputs'] === [] || ! array_is_list($r['inputs'])) ? $r['inputs'] : [];
            foreach ($inputs as $input => $v) {
                $v = self::str($v);
                if ($v !== '' && isset($stepOf[$v]) && $stepOf[$v] > $i) {
                    $out[] = "{$T}: {$W}의 입력 「{$input}」에는 같거나 앞 단계 항목만 넣을 수 있습니다";
                }
            }
            foreach (is_array($r['map'] ?? null) ? array_values($r['map']) : [] as $m) {
                $key = self::str(is_array($m) ? ($m['key'] ?? '') : '');
                $fi = array_search($key, $keys, true);
                if ($fi === false) {
                    continue;
                }
                if ($stepOf[$key] > $i || ! in_array($fields[$fi]['type'], self::STEP_ADJUST_TYPES, true)) {
                    $out[] = "{$T}: {$W}이 받을 값 「{$key}」은 같거나 앞 단계의 글자 · 숫자 항목이어야 합니다";
                }
            }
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
            if ((in_array($f['type'], self::PICK_TYPES, true) || $f['type'] === 'checkbox') && $f['source'] === null && $f['choices'] === []) {
                $out[] = "{$title} 「{$f['label']}」에 보기가 없습니다";
            }
        }
        $steps = self::steps(self::cfg($cfg));
        $keys = array_column($fields, 'key');
        foreach ($steps as $i => $st) {
            $n = $i + 1;
            if (trim($st['title']) === '') {
                $out[] = "{$title}: {$n}단계 제목을 적어 주세요";
            }
            if (array_intersect($st['keys'], $keys) === []) {
                $out[] = "{$title}: {$n}단계에 입력 항목이 없습니다";
            }
        }
        if ($steps !== []) {
            foreach ($fields as $f) {
                if (array_filter($steps, fn (array $st): bool => in_array($f['key'], $st['keys'], true)) === []) {
                    $out[] = "{$title} 「{$f['label']}」의 단계를 골라 주세요";
                }
            }
        }

        return $out;
    }

    /**
     * 여러 개 고르기의 저장 규칙 — 저장값의 쉼표, 최소 · 최대 개수(form.ts multiErrors 와 같은 문장)
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $r
     * @return list<string>
     */
    private static function multiErrors(array $f, array $r, string $T): array
    {
        $out = [];
        $label = $f['label'];
        $choices = $f['choices'];
        if (array_filter($choices, fn (array $o): bool => str_contains($o['value'], ',')) !== []) {
            $out[] = "{$T} 「{$label}」: 여러 개 고르기 항목의 값에는 쉼표를 쓸 수 없습니다";
        }
        // 상위 항목이 있으면 상위값마다 보기 수가 다르다 — 가장 많은 쪽을 기준으로 본다
        $n = $f['parent'] !== '' ? max([0, ...array_count_values(array_map(fn (array $o): string => $o['parent'], $choices))]) : count($choices);
        $bad = fn (string $k, int $lo): bool => array_key_exists($k, $r) && $r[$k] !== null && $r[$k] !== ''
            && ($r[$k] !== $f[$k] || $f[$k] < $lo || ($n > 0 && $f[$k] > $n));
        if ($bad('min', 0)) {
            $out[] = "{$T} 「{$label}」의 최소 개수는 0~보기 수({$n}개)입니다";
        }
        if ($bad('max', 1)) {
            $out[] = "{$T} 「{$label}」의 최대 개수는 1~보기 수({$n}개)이고, 비우면 제한이 없습니다";
        }
        if ($f['max'] > 0 && $f['min'] > $f['max']) {
            $out[] = "{$T} 「{$label}」의 최소 개수가 최대 개수보다 큽니다";
        }

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : '';
    }
}
