<?php

namespace Tests\Unit\Support;

use App\Support\ListRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 목록 노드의 저장 규칙 — 대화 실행 서비스 · 관리자 화면의 list.ts 와 같은 규칙인지 같은 사례로 본다(botstudio-runtime/test/list.test.ts).
 */
class ListRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function cfg(array $patch = []): array
    {
        return [...[
            'from' => 'manual',
            'fields' => [
                ['key' => 'name', 'label' => '지점', 'type' => 'text'],
                ['key' => 'price', 'label' => '월 이용료', 'type' => 'number'],
                ['key' => 'state', 'label' => '상태', 'type' => 'text'],
                ['key' => 'img', 'label' => '사진', 'type' => 'image'],
                ['key' => 'url', 'label' => '안내', 'type' => 'link'],
            ],
            'rows' => [
                ['name' => '강남점', 'price' => '1250000', 'state' => '01', 'img' => 'https://img.example.test/a.png', 'url' => 'https://example.test/b/1'],
                ['name' => '판교점', 'price' => '', 'state' => '02', 'img' => '', 'url' => ''],
            ],
            'maps' => [
                ['field' => 'state', 'how' => 'table', 'codes' => [['code' => '01', 'label' => '운영 중']], 'missing' => 'keep', 'emptyLabel' => '확인 중', 'suffix' => ''],
                ['field' => 'price', 'how' => 'amount', 'codes' => [], 'missing' => 'empty', 'emptyLabel' => '문의', 'suffix' => '원'],
            ],
            'layout' => 'grid', 'cols' => 3, 'max' => 0,
            'html' => '<div class="cell s{state}"><img class="thumb" src="{img}" alt="{name}"><b>{name}</b>{state_label}{price_label}</div>',
            'css' => ".lst { gap: 8px; }\n.cell { display: grid; }\n@media (min-width: 600px) { .cell { gap: 6px; } }\n.thumb { background: url(\"https://img.example.test/bg.png\"); }",
            'title' => '지점을 골라 주세요', 'emptyText' => '', 'failText' => '', 'failExit' => true,
            'pick' => 'next', 'saveTo' => 'selected_branch', 'as' => 'picked', 'map' => [['field' => 'state_label', 'to' => 'branch_state']], 'echo' => true, 'echoField' => 'name',
        ], ...$patch];
    }

    /** @return list<string> */
    private function errors(array $patch = []): array
    {
        return ListRules::errors(json_decode((string) json_encode($this->cfg($patch))), '「목록」');
    }

    public function test_a_well_formed_list_has_no_errors(): void
    {
        $this->assertSame([], $this->errors());
    }

    public function test_an_old_style_list_without_a_template_is_not_checked_here(): void
    {
        $this->assertSame([], ListRules::errors((object) ['source' => 'reservations', 'columns' => ['when'], 'saveTo' => 'x'], '「옛 목록」'));
    }

    public function test_a_tool_column_named_no_is_a_field_but_label_suffixes_are_reserved(): void
    {
        $fields = [...$this->cfg()['fields'], ['key' => 'no', 'label' => '번호', 'type' => 'text']];
        $this->assertSame([], $this->errors(['fields' => $fields]));
        $this->assertNotEmpty(preg_grep('/예약/', $this->errors(['fields' => [...$fields, ['key' => 'x_label', 'label' => 'x', 'type' => 'text']]])));
    }

    public function test_limits_and_names(): void
    {
        $fields = $this->cfg()['fields'];
        $this->assertNotEmpty(preg_grep('/Bad-Key/', $this->errors(['fields' => [...$fields, ['key' => 'Bad-Key', 'label' => 'x', 'type' => 'text']]])));
        $this->assertNotEmpty(preg_grep('/겹칩니다/', $this->errors(['fields' => [...$fields, ['key' => 'name', 'label' => 'x', 'type' => 'text']]])));
        $this->assertNotEmpty(preg_grep('/숫자여야/', $this->errors(['rows' => [['name' => 'a', 'price' => '1,000']]])));
        $this->assertNotEmpty(preg_grep('/http\(s\) 주소/', $this->errors(['rows' => [['name' => 'a', 'img' => 'javascript:alert(1)']]])));
        $this->assertNotEmpty(preg_grep('/1~20/', $this->errors(['rows' => array_fill(0, 21, ['name' => 'a'])])));
        $this->assertNotEmpty($this->errors(['cols' => 5]));
        $this->assertNotEmpty($this->errors(['max' => 21]));
        $this->assertNotEmpty($this->errors(['layout' => 'circle']));
        $this->assertNotEmpty(preg_grep('/링크/', $this->errors(['pick' => 'link', 'linkField' => ''])));
        $this->assertNotEmpty($this->errors(['as' => '9x']));
        $this->assertNotEmpty($this->errors(['map' => [['field' => 'name', 'to' => 'Bad']]]));
        $this->assertNotEmpty(preg_grep('/두 번 골랐습니다/', $this->errors(['maps' => [...$this->cfg()['maps'], ['field' => 'state', 'how' => 'table', 'codes' => []]]])));
        $this->assertNotEmpty(preg_grep('/두 번 있습니다/', $this->errors(['maps' => [['field' => 'state', 'how' => 'table', 'codes' => [['code' => '1', 'label' => 'a'], ['code' => '1', 'label' => 'b']]]]])));
        $this->assertNotEmpty($this->errors(['title' => str_repeat('가', 501)]));
    }

    /** @return array<string, array{0: string}> */
    public static function badTemplates(): array
    {
        return array_map(fn (string $html): array => [$html], [
            'script' => '<script>x</script>', '이벤트 속성' => '<div onclick="x">', 'style 속성' => '<p style="color:red">',
            'javascript 주소' => '<img src="javascript:alert(1)">', '태그 이름 자리' => '<{tag}>', '속성 이름 자리' => '<div {name}="x">',
            'title 의 자리' => '<div title="{t}">', '대문자 IFRAME' => '<IFRAME src=x>', 'href 의 자리' => '<a href="{u}">',
        ]);
    }

    #[DataProvider('badTemplates')]
    public function test_template_rules(string $html): void
    {
        $this->assertSame([], ListRules::templateErrors('<div class="{a}"><img src="{b}" alt="{c}">{d}</div>'));
        $this->assertNotEmpty(ListRules::templateErrors($html));
    }

    /** @return array<string, array{0: string}> */
    public static function cssBypasses(): array
    {
        return array_map(fn (string $css): array => [$css], [
            '주석 사이에 끼운 @import' => '@im/**/port url(https://e.test/a.css);',
            '대문자 @import' => '@IMPORT "https://e.test/a.css";',
            '@font-face' => '@font-face { src: url(https://e.test/f.woff) }',
            '대문자 · 공백 url(javascript:)' => '.a { background: URL( javascript:alert(1) ) }',
            '줄바꿈 · http url()' => ".a { background: url(\n\"http://e.test/x.png\"\n) }",
            'data: url()' => '.a { background: url(data:image/png;base64,AAAA) }',
            '스킴 없는 url()' => '.a { background: url(//e.test/x.png) }',
            'image-set' => '.a { background-image: image-set("https://e.test/x.png" 1x) }',
            'expression' => '.a { width: expression(alert(1)) }',
            '역슬래시 이스케이프' => '.a { x: e\\78 pression(1) }',
            '</style' => '.a { color: red } </style><script>alert(1)</script>',
            '< 글자' => '.a { content: "<" }',
            '} 로 범위 벗어나기' => '.a { color: red } } body { display: none }',
            'CSS 중첩' => '.a { color: red; .b { color: blue } }',
            '겹친 @media' => '@media screen { @media print { .a { color: red } } }',
            '상자의 이웃(~)' => '.lst ~ div { display: none }',
            '상자의 이웃(+)' => '.lst+p { color: red }',
            '앞에 붙은 결합자' => '+ .a { color: red }',
            '닫히지 않은 주석' => '.a { color: red } /* 닫히지 않은 주석',
            '닫히지 않은 덩어리' => 'body { color: red',
            'behavior' => '.a { behavior: url(https://e.test/x.htc) }',
            '덩어리 밖 문장' => 'color: red;',
            '가짜 클래스 인자 안의 공백 뒤 이웃(~)' => '.lst:not(.a .b) ~ * { display: none }',
            '가짜 클래스 인자 안의 쉼표 · 공백 뒤 이웃(+)' => '.lst:is(.lst, .x .y) + * { color: red }',
            '대괄호 안의 공백 뒤 이웃' => '.lst[data-x="a b"]~p { color: red }',
        ]);
    }

    #[DataProvider('cssBypasses')]
    public function test_css_bypasses_are_refused(string $css): void
    {
        $this->assertNotEmpty(ListRules::cssErrors($css));
    }

    public function test_ordinary_css_passes(): void
    {
        $css = "/* 설명 */ .lst { gap: 4px }\n.lst > .item:hover, .item.on { color: #f00; background: url(\"https://img.example.test/bg.png\") }\n@media (max-width: 400px) { .item { font-size: 12px } }\n.a ~ .b { margin: 0 }";
        $this->assertSame([], ListRules::cssErrors($css));
    }

    public function test_safe_link_is_the_same_rule_as_the_runtime(): void
    {
        $this->assertTrue(ListRules::safeLink('https://example.test/a?b=1#c'));
        $this->assertTrue(ListRules::safeLink('http://host.docker.internal:8411/products/1/page'));
        foreach (['javascript:alert(1)', '/relative', 'https://e.test/"x', 'https://e.test/a b', 'https://e.test/'.str_repeat('a', 2100)] as $bad) {
            $this->assertFalse(ListRules::safeLink($bad), $bad);
        }
    }
}
