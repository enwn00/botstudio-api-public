<?php

namespace Tests\Unit\Support;

use App\Support\WebRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 웹 콘텐츠 노드의 저장 규칙 — 대화 실행 서비스 · 관리자 화면의 web.ts 와 같은 규칙인지 같은 사례로 본다(botstudio-runtime/test/web.test.ts).
 */
class WebRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function cfg(array $patch = []): array
    {
        return [...[
            'from' => 'url', 'url' => 'https://example.test/b/{branch_id}?q={q}', 'html' => '', 'selector' => 'main#product > div.contents_area, article',
            'title' => '{branch} 안내', 'desc' => '', 'showSource' => true, 'fold' => true, 'images' => true, 'display' => 'card', 'open' => 'button', 'failText' => '',
        ], ...$patch];
    }

    public function test_a_well_formed_web_node_has_no_errors(): void
    {
        $this->assertSame([], WebRules::errors($this->cfg(), '「웹」'));
        $this->assertSame([], WebRules::errors($this->cfg(['from' => 'html', 'url' => '', 'html' => '<p>안내</p>', 'display' => 'sheet', 'open' => 'auto']), '「웹」'));
    }

    /** @return array<string, array{string, string}> */
    public static function badUrls(): array
    {
        return [
            '비었음' => ['', '넣어 주세요'],
            '호스트에 변수' => ['https://{host}/b', '호스트'],
            '도메인 끝에 변수' => ['https://example.test.{tld}/b', '호스트'],
            '스킴 자리에 변수' => ['{base}/b', 'http'],
            'http(s) 아님' => ['ftp://example.test/', 'http'],
            '공백' => ['https://example.test/a b', '공백'],
            '사용자 정보' => ['https://user@example.test/', '호스트'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_url_rules_keep_variables_out_of_the_host(string $url, string $expected): void
    {
        $this->assertStringContainsString($expected, (string) WebRules::urlError($url));
    }

    /** @return array<string, array{string}> */
    public static function badSelectors(): array
    {
        return ['가상 클래스' => ['a:hover'], '이웃' => ['div + p'], '형제' => ['p ~ p'], '함수' => ['div:has(p)'], '중괄호' => ['*{}']];
    }

    #[DataProvider('badSelectors')]
    public function test_only_supported_selectors_are_saved(string $selector): void
    {
        $this->assertNotNull(WebRules::selectorError($selector));
    }

    public function test_limits_and_choices(): void
    {
        $T = '「웹」';
        $has = fn (array $patch, string $part): bool => count(array_filter(WebRules::errors($this->cfg($patch), $T), fn (string $e): bool => str_contains($e, $part))) > 0;
        $this->assertTrue($has(['from' => 'html', 'html' => '   '], '비어'));
        $this->assertTrue($has(['from' => 'html', 'html' => str_repeat('x', 20001)], '20,000자'));
        $this->assertTrue($has(['from' => 'page'], '가져올 곳'));
        $this->assertTrue($has(['display' => 'popup'], '표시 방식'));
        $this->assertTrue($has(['open' => 'hover'], '열리는 방식'));
        $this->assertTrue($has(['title' => str_repeat('가', 101)], '카드 제목'));
        $this->assertTrue($has(['failText' => str_repeat('가', 201)], '불러오지 못했을 때'));
        $this->assertTrue($has(['from' => 'html', 'html' => str_repeat('<p>가</p>', 2000), 'desc' => str_repeat('나', 200), 'extra' => str_repeat('다', 20000)], '60KB'));
    }

    /** 노드 CSS — 목록 CSS 와 같은 검사, 상자는 .web(상자 밖 이웃을 가리키면 거절) */
    public function test_node_css_uses_the_list_css_rules_with_the_web_box(): void
    {
        $T = '「웹」';
        $css = ".web { font-family: Futura, sans-serif; }\n.pd-h { font-size: 14px; }\n.web-btn.pri { background: #000; }\n.pd-photo { background: url(https://example.test/bg.png); }\n.a + .b { color: red; }";
        $this->assertSame([], WebRules::errors($this->cfg(['css' => $css]), $T));
        $has = fn (array $patch, string $part): bool => count(array_filter(WebRules::errors($this->cfg($patch), $T), fn (string $e): bool => str_contains($e, $part))) > 0;
        $this->assertTrue($has(['css' => '@import url(https://x.test/a.css);'], '@규칙'));
        $this->assertTrue($has(['css' => 'p { background: url(http://x.test/a.png) }'], 'https://'));
        $this->assertTrue($has(['css' => 'p { color: red } </style>'], '역슬래시'));
        $this->assertTrue($has(['css' => '.web + p { color: red }'], '웹 콘텐츠 상자 밖'));
        $this->assertTrue($has(['css' => '.web ~ div { color: red }'], '웹 콘텐츠 상자 밖'));
        $this->assertTrue($has(['css' => str_repeat('x', 8001)], '8,000자'));
    }
}
