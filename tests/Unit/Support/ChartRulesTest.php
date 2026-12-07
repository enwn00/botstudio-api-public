<?php

namespace Tests\Unit\Support;

use App\Support\ChartRules;
use PHPUnit\Framework\TestCase;

/**
 * 차트 노드의 저장 · 공개 규칙 — 대화 실행 서비스 · 관리자 화면의 chart.ts 와 같은 사례 · 같은 문장(botstudio-runtime/test/chart.test.ts).
 */
class ChartRulesTest extends TestCase
{
    private const T = '「주문 차트」';

    /** @return array<string, mixed> */
    private function cfg(array $patch = []): array
    {
        return [...[
            'source' => 'daily_orders', 'kind' => 'line', 'x' => 'day', 'series' => [['field' => 'orders', 'label' => '주문 수'], ['field' => 'cancels', 'label' => '취소 수', 'color' => 'red']],
            'unit' => '건', 'title' => '최근 7일 주문', 'desc' => '', 'max' => 31,
        ], ...$patch];
    }

    public function test_a_well_formed_chart_has_no_errors(): void
    {
        $this->assertSame([], ChartRules::errors($this->cfg(), self::T));
        $this->assertSame([], ChartRules::publishErrors($this->cfg(), self::T));
        $this->assertSame([], ChartRules::errors(json_decode((string) json_encode($this->cfg())), self::T), '저장 요청처럼 객체로 와도 같다');
    }

    public function test_save_rules_match_the_runtime_sentences(): void
    {
        $T = self::T;
        $four = array_map(fn (int $i): array => ['field' => "v{$i}", 'label' => "값{$i}"], [1, 2, 3, 4]);
        $this->assertSame([
            "{$T}: 차트 모양은 「선」 · 「막대」 중 하나여야 합니다", "{$T}: 계열은 3개까지입니다", "{$T}: 단위는 10자까지입니다", "{$T}: 그릴 점 수는 1~60입니다",
        ], ChartRules::errors($this->cfg(['kind' => 'pie', 'series' => $four, 'max' => 61, 'unit' => '원원원원원원원원원원원']), $T));
        $this->assertSame([
            "{$T}의 1번째 계열: 색은 파랑 · 주황 · 초록 · 보라 · 빨강 중 하나여야 합니다", "{$T}: 같은 칸을 계열 둘에 쓸 수 없습니다",
        ], ChartRules::errors($this->cfg(['series' => [['field' => 'orders', 'label' => '주문', 'color' => 'pink'], ['field' => 'orders', 'label' => '또 주문']]]), $T));
        $this->assertSame(["{$T}: 가로축 칸 이름은 영문으로 시작하는 영문 · 숫자 · 밑줄 30자까지입니다"], ChartRules::errors($this->cfg(['x' => 'a.b']), $T));
        $this->assertSame(["{$T}: 계열 목록의 모양이 맞지 않습니다"], ChartRules::errors($this->cfg(['series' => 'orders']), $T));
    }

    public function test_publish_needs_source_x_and_series(): void
    {
        $T = self::T;
        $this->assertSame([
            "{$T}: 원본 목록 변수를 골라 주세요", "{$T}: 가로축 칸을 골라 주세요", "{$T}: 계열(세로축 숫자 칸)을 하나 이상 넣어 주세요",
        ], ChartRules::publishErrors(['source' => '', 'x' => '', 'series' => []], $T));
    }
}
