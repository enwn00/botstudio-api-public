<?php

namespace App\Support;

/**
 * 차트 노드 설정의 저장 · 공개 규칙 — 대화 실행 서비스 · 관리자 화면의 chart.ts(chartCfgErrors · chartPublishErrors)와 같은 상한 · 문장.
 * 목록 변수를 읽어 그리는 것은 대화 실행 서비스가 노드를 실행할 때 한다 — 여기서는 저장 · 공개를 막아 관리자에게 알린다.
 */
class ChartRules
{
    public const LIMITS = ['series' => 3, 'field' => 30, 'label' => 20, 'unit' => 10, 'title' => 60, 'desc' => 200, 'points' => 60, 'defaultPoints' => 31, 'x' => 100, 'text' => 500, 'cfgBytes' => 16 * 1024];

    public const KINDS = ['line', 'bar'];

    /** 정해 둔 다섯 색(이름 → 표시명) — 실제 색은 화면이 정한다 */
    public const COLORS = ['blue' => '파랑', 'orange' => '주황', 'green' => '초록', 'purple' => '보라', 'red' => '빨강'];

    /** 칸 이름 — 영문으로 시작하는 영문 · 숫자 · 밑줄 30자까지 */
    private const FIELD = '/^[A-Za-z_][A-Za-z0-9_]{0,29}$/';

    /**
     * 저장을 막는 규칙 — 상한 · 값의 범위. $T 는 노드 이름(「…」)
     *
     * @return list<string>
     */
    public static function errors(mixed $cfg, string $T): array
    {
        $L = self::LIMITS;
        $c = self::arr($cfg);
        $out = [];
        $spec = self::spec($c);
        if (array_key_exists('kind', $c) && ! in_array($c['kind'], self::KINDS, true)) {
            $out[] = "{$T}: 차트 모양은 「선」 · 「막대」 중 하나여야 합니다";
        }
        if (array_key_exists('series', $c) && ! (is_array($c['series']) && array_is_list($c['series']))) {
            $out[] = "{$T}: 계열 목록의 모양이 맞지 않습니다";
        }
        if (count($spec['series']) > $L['series']) {
            $out[] = "{$T}: 계열은 {$L['series']}개까지입니다";
        }
        if ($spec['x'] !== '' && preg_match(self::FIELD, $spec['x']) !== 1) {
            $out[] = "{$T}: 가로축 칸 이름은 영문으로 시작하는 영문 · 숫자 · 밑줄 {$L['field']}자까지입니다";
        }
        foreach ($spec['series'] as $i => $s) {
            $n = "{$T}의 ".($i + 1).'번째 계열';
            if (preg_match(self::FIELD, $s['field']) !== 1) {
                $out[] = "{$n}: 칸 이름은 영문으로 시작하는 영문 · 숫자 · 밑줄 {$L['field']}자까지입니다";
            }
            if (mb_strlen($s['label']) > $L['label']) {
                $out[] = "{$n}: 표시명은 {$L['label']}자까지입니다";
            }
            if ($s['rawColor'] !== null && ! array_key_exists((string) (is_string($s['rawColor']) ? $s['rawColor'] : ''), self::COLORS)) {
                $out[] = "{$n}: 색은 ".implode(' · ', self::COLORS).' 중 하나여야 합니다';
            }
        }
        $fields = array_values(array_filter(array_column($spec['series'], 'field'), fn (string $f): bool => $f !== ''));
        if (count(array_unique($fields)) !== count($fields)) {
            $out[] = "{$T}: 같은 칸을 계열 둘에 쓸 수 없습니다";
        }
        foreach ([['unit', '단위는'], ['title', '제목은'], ['desc', '설명은']] as [$k, $name]) {
            if (mb_strlen($spec[$k]) > $L[$k]) {
                $out[] = "{$T}: {$name} {$L[$k]}자까지입니다";
            }
        }
        if (array_key_exists('max', $c) && $c['max'] !== null && $c['max'] !== $spec['max']) {
            $out[] = "{$T}: 그릴 점 수는 1~{$L['points']}입니다";
        }
        if (mb_strlen($spec['emptyText']) > $L['text']) {
            $out[] = "{$T}: 0건 문구는 {$L['text']}자까지입니다";
        }
        if (mb_strlen($spec['failText']) > $L['text']) {
            $out[] = "{$T}: 불러오지 못했을 때 문구는 {$L['text']}자까지입니다";
        }
        if (strlen((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $L['cfgBytes']) {
            $out[] = "{$T}: 차트 설정이 ".($L['cfgBytes'] / 1024).'KB 를 넘습니다';
        }

        return $out;
    }

    /**
     * 공개를 막는 규칙 — 원본 · 가로축 · 계열 하나 이상
     *
     * @return list<string>
     */
    public static function publishErrors(mixed $cfg, string $T): array
    {
        $spec = self::spec(self::arr($cfg));
        $out = [];
        if ($spec['source'] === '') {
            $out[] = "{$T}: 원본 목록 변수를 골라 주세요";
        }
        if ($spec['x'] === '') {
            $out[] = "{$T}: 가로축 칸을 골라 주세요";
        }
        if ($spec['series'] === []) {
            $out[] = "{$T}: 계열(세로축 숫자 칸)을 하나 이상 넣어 주세요";
        }

        return $out;
    }

    /**
     * chart.ts chartSpec 과 같은 모양으로 읽는다
     *
     * @param  array<string, mixed>  $c
     * @return array{source: string, x: string, series: list<array{field: string, label: string, rawColor: mixed}>, unit: string, title: string, desc: string, max: int, emptyText: string, failText: string}
     */
    private static function spec(array $c): array
    {
        $L = self::LIMITS;
        $series = [];
        foreach (is_array($c['series'] ?? null) ? array_values($c['series']) : [] as $s) {
            $o = self::arr($s);
            $field = self::str($o['field'] ?? '');
            $series[] = ['field' => $field, 'label' => self::str($o['label'] ?? '') !== '' ? self::str($o['label']) : $field, 'rawColor' => $o['color'] ?? null];
        }
        $max = $c['max'] ?? null;

        return [
            'source' => self::str($c['source'] ?? ''), 'x' => self::str($c['x'] ?? ''), 'series' => $series,
            'unit' => self::str($c['unit'] ?? ''), 'title' => self::str($c['title'] ?? ''), 'desc' => self::str($c['desc'] ?? ''),
            'max' => is_int($max) && $max >= 1 && $max <= $L['points'] ? $max : $L['defaultPoints'],
            'emptyText' => self::str($c['emptyText'] ?? ''), 'failText' => self::str($c['failText'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private static function arr(mixed $v): array
    {
        $a = is_object($v) ? json_decode((string) json_encode($v), true) : $v;

        return is_array($a) && ! array_is_list($a) ? $a : [];
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : (is_int($v) || is_float($v) ? (string) $v : '');
    }
}
