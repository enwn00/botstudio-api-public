<?php

namespace Tests\Unit\Support;

use App\Support\FormRules;
use PHPUnit\Framework\TestCase;

/**
 * 입력 폼 노드의 저장 · 공개 규칙 — 대화 실행 서비스 · 관리자 화면의 form.ts 와 같은 사례 · 같은 문장(botstudio-runtime/test/form.test.ts).
 */
class FormRulesTest extends TestCase
{
    private const T = '「회원 확인」';

    /** @return array<string, mixed> */
    private function field(array $patch = []): array
    {
        return [...['key' => 'name', 'label' => '이름', 'type' => 'text', 'required' => true, 'visible' => null], ...$patch];
    }

    private function has(array $cfg, string $part): bool
    {
        return count(array_filter(FormRules::errors($cfg, self::T), fn (string $e): bool => str_contains($e, $part))) > 0;
    }

    public function test_save_rules_match_the_runtime_sentences(): void
    {
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'Name'])]], '「이름」의 저장 이름은 영문 소문자·숫자·밑줄만 쓸 수 있습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(), $this->field(['label' => '이름 2'])]], '의 저장 이름 「name」가 겹칩니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'phone', 'type' => 'phone_verify']), $this->field(['key' => 'phone_verified'])]], '「phone_verified」가 겹칩니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'sys_name'])]], 'sys_ 로 시작할 수 없습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'signature'])]], '종류 「signature」를 알 수 없습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'radio', 'options' => ['A', 'A']])]], '보기 「A」가 겹칩니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['visible' => ['target' => 'later', 'op' => 'eq', 'value' => 'x']]), $this->field(['key' => 'later', 'label' => '뒤'])]], '보이는 조건은 앞 항목만'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'p1', 'type' => 'phone_verify']), $this->field(['key' => 'p2', 'type' => 'phone_verify'])]], '휴대폰 인증 항목은 하나만'));
        $this->assertTrue($this->has(['fields' => array_map(fn (int $i): array => $this->field(['key' => "f{$i}"]), range(0, 30))], '30개까지'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'select', 'options' => array_map(fn (int $i): string => "보기{$i}", range(0, 100))])]], '보기는 100개까지'));
        $this->assertTrue($this->has(['fields' => 'x'], '모양이 맞지 않습니다'));
        $this->assertSame([], FormRules::errors(['fields' => [$this->field(['visible' => ['target' => 'member_kind', 'op' => 'eq', 'value' => '법인']])]], self::T));
        $this->assertSame([], FormRules::errors(['fields' => []], self::T), '만드는 중인 빈 폼은 저장할 수 있다');
    }

    public function test_new_field_rules_match_the_runtime_sentences(): void
    {
        $cats = [['value' => 'A', 'label' => '회의실'], ['value' => 'B', 'label' => '라운지']];
        $subs = [['value' => 'A1', 'label' => '소회의실', 'parent' => 'A'], ['value' => 'A2', 'label' => '대회의실', 'parent' => 'A'], ['value' => 'B1', 'label' => '자유석', 'parent' => 'B']];
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'sub', 'type' => 'select', 'parent' => 'cat', 'choices' => $subs])]], '상위 항목은 앞에 있는 선택 항목만'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'cat', 'type' => 'radio', 'choices' => $cats]), $this->field(['key' => 'sub', 'label' => '세부', 'type' => 'select', 'parent' => 'cat', 'choices' => [['value' => 'X1', 'label' => '엑스', 'parent' => 'X']]])]], '상위값 「X」가 「이름」의 저장값에 없습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'radio', 'choices' => [['value' => 'a', 'label' => '가', 'parent' => 'p']]])]], '상위 항목을 고르지 않았습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'radio', 'choices' => $cats, 'mask' => 'name'])]], '마스킹을 쓸 수 없습니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['keepRaw' => true])]], '마스킹을 고른 항목만 원본을'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'phone_verify', 'verify' => ['tries' => 11]])]], '인증 설정은 횟수 1~10'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'k', 'type' => 'radio', 'choices' => $cats]), $this->field(['visible' => ['target' => 'k', 'op' => 'in', 'value' => '', 'values' => []]])]], '값을 하나 이상'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'radio', 'choices' => $cats, 'columns' => 5])]], '한 줄에 1~4개'));
        $this->assertTrue($this->has(['fields' => [$this->field(['maxLength' => 501])]], '최대 글자 수는 1~500'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'number', 'digits' => ['min' => 8, 'max' => 6]])]], '자릿수는'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'radio', 'choices' => [['value' => 'a', 'label' => '가'], ['value' => 'a', 'label' => '나']]])]], '보기 「a」가 겹칩니다'));
        $this->assertTrue($this->has(['fields' => [$this->field(['type' => 'date', 'range' => 'past'])]], '날짜 범위는'));
        $this->assertTrue($this->has(['fields' => [$this->field(['key' => 'a', 'type' => 'address']), $this->field(['key' => 'a_zip', 'label' => '우편'])]], '「a_zip」가 겹칩니다'));
        $this->assertSame([], FormRules::errors(['fields' => [$this->field(['key' => 'cat', 'type' => 'radio', 'choices' => $cats]), $this->field(['key' => 'sub', 'label' => '세부', 'type' => 'select', 'parent' => 'cat', 'choices' => $subs, 'columns' => 2]), $this->field(['key' => 'nm', 'mask' => 'name', 'keepRaw' => true, 'maxLength' => 20]), $this->field(['key' => 'ok', 'type' => 'consent']), $this->field(['key' => 'p', 'type' => 'phone_verify', 'verify' => ['tries' => 5, 'ttlMin' => 2, 'resendSec' => 30]])]], self::T));
    }

    public function test_check_rules_match_the_runtime_sentences(): void
    {
        $check = [
            'tool' => 'coupon_check', 'inputs' => ['쿠폰 번호' => 'name'], 'pass' => ['path' => 'result', 'value' => 'OK'], 'messagePath' => 'message',
            'map' => [['path' => 'coupon.name', 'key' => 'coupon_name']],
        ];
        $form = fn (array $patch): array => ['fields' => [$this->field()], 'check' => [...$check, ...$patch]];
        $this->assertSame([], FormRules::errors($form([]), self::T));
        $this->assertTrue($this->has($form(['pass' => ['path' => 'result[0]', 'value' => 'OK']]), '응답 경로는 점으로 이은'));
        $this->assertTrue($this->has($form(['pass' => ['path' => 'result', 'value' => '']]), '통과 값을 적어 주세요'));
        $this->assertTrue($this->has($form(['map' => [['path' => 'x', 'key' => 'name']]]), '「name」가 겹칩니다'), '항목 이름과 겹치면 안 된다');
        $this->assertTrue($this->has($form(['map' => [['path' => 'x', 'key' => 'sys_x']]]), 'sys_ 제외'));
        $this->assertTrue($this->has($form(['maxTries' => 11]), '실패 횟수는 1~10번'));
        $this->assertTrue($this->has($form(['field' => 'nope']), '「nope」이 이 폼에 없습니다'));
        $this->assertTrue($this->has($form(['inputs' => ['쿠폰 번호' => '{name}']]), '항목 · 변수 이름만'));
        $this->assertSame([self::T.': 제출 시 검증 설정의 모양이 맞지 않습니다'], FormRules::errors(['fields' => [], 'check' => 'x'], self::T));
        $this->assertSame([], FormRules::errors(['fields' => [$this->field()], 'check' => ['tool' => '']], self::T), '도구를 고르지 않았으면 검증하지 않는다');
    }

    /** 선택지를 API 로 불러오는 항목 — form-options.test.ts 의 저장 규칙과 같은 사례 · 문장 */
    public function test_choice_source_rules_match_the_runtime_sentences(): void
    {
        $region = $this->field(['key' => 'region', 'label' => '지역', 'type' => 'select', 'source' => ['tool' => 'sample_regions', 'inputs' => [], 'list' => 'regions', 'value' => 'code', 'label' => 'name']]);
        $branch = $this->field(['key' => 'branch', 'label' => '지점', 'type' => 'select', 'parent' => 'region', 'source' => ['tool' => 'sample_branches', 'inputs' => ['지역' => 'region'], 'list' => 'branches', 'value' => 'code', 'label' => 'name', 'emptyText' => '이 지역에는 아직 지점이 없어요.']]);
        $src = fn (array $f, array $patch): array => [...$f, 'source' => [...$f['source'], ...$patch]];
        $errors = fn (array $fields): array => FormRules::errors(['fields' => $fields], '「폼」');

        $this->assertSame([], $errors([$region, $branch]));
        $this->assertSame([], FormRules::publishErrors(['fields' => [$region, $branch]], '「폼」'), '보기가 없어도 API 로 불러오면 공개할 수 있다');
        $this->assertContains('「폼」 「지역」은 선택 항목만 보기를 API 로 불러올 수 있습니다', $errors([[...$region, 'type' => 'text']]));
        $this->assertContains('「폼」 「지역」의 API 도구를 골라 주세요', $errors([$src($region, ['tool' => ''])]));
        $this->assertContains('「폼」 「지역」의 API 입력은 10개까지이고 항목 · 변수 이름만 넣을 수 있습니다', $errors([$src($region, ['inputs' => ['a' => 'Bad Name']])]));
        $eleven = array_combine(array_map(fn (int $i): string => "i{$i}", range(0, 10)), array_map(fn (int $i): string => "v{$i}", range(0, 10)));
        $this->assertContains('「폼」 「지역」의 API 입력은 10개까지이고 항목 · 변수 이름만 넣을 수 있습니다', $errors([$src($region, ['inputs' => $eleven])]));
        $this->assertContains('「폼」 「지역」의 API 입력은 앞에 있는 항목만 쓸 수 있습니다', $errors([$src($region, ['inputs' => ['a' => 'branch']]), [...$src($branch, ['inputs' => []]), 'parent' => '']]));
        $this->assertContains('「폼」 「지역」의 API 입력에는 가리는 항목을 쓸 수 없습니다', $errors([$this->field(['key' => 'code', 'label' => '쿠폰 번호', 'mask' => 'name']), $src($region, ['inputs' => ['a' => 'code']])]));
        $this->assertContains('「폼」 「지점」은 상위 항목 「지역」을 API 입력에 넣어야 합니다', $errors([$region, $src($branch, ['inputs' => []])]));
        $this->assertContains('「폼」 「지역」의 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 100자까지입니다(예: data.items)', $errors([$src($region, ['value' => ''])]));
        $this->assertContains('「폼」 「지역」의 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 100자까지입니다(예: data.items)', $errors([$src($region, ['list' => 'a..b'])]));
        $this->assertContains('「폼」 「지역」의 0건 문구는 60자까지입니다', $errors([$src($region, ['emptyText' => str_repeat('가', 61)])]));
        $this->assertSame([], $errors([$region, $this->field(['key' => 'room', 'label' => '방', 'type' => 'radio', 'parent' => 'region', 'choices' => [['value' => 'A', 'label' => 'A', 'parent' => 'SEOUL']]])]), '상위가 API 인 직접 입력 하위는 상위값을 보지 않는다');
        $this->assertContains('「폼」의 저장 이름 「region_label」가 겹칩니다', $errors([$region, $this->field(['key' => 'region_label'])]), '{key}_label 은 늘 만든다');
    }

    public function test_publish_rules(): void
    {
        $this->assertSame([self::T.'에 입력 항목이 없습니다'], FormRules::publishErrors(['fields' => []], self::T));
        $this->assertSame([self::T.' 「이름」에 보기가 없습니다'], FormRules::publishErrors(['fields' => [$this->field(['type' => 'radio', 'options' => []])]], self::T));
    }

    public function test_display_and_open_rules_match_the_runtime_sentences(): void
    {
        $form = fn (array $c): array => FormRules::errors(['fields' => [$this->field()], ...$c], self::T);
        $this->assertSame([], $form(['display' => 'sheet', 'open' => 'auto']));
        $this->assertSame([], $form(['display' => 'card', 'open' => 'button']));
        $this->assertSame([
            self::T.': 표시 방식은 「카드」 · 「전체 화면 시트」 중 하나여야 합니다',
            self::T.': 열리는 방식은 「버튼을 누르면」 · 「바로」 중 하나여야 합니다',
        ], $form(['display' => 'popup', 'open' => 'later']));
        $this->assertSame([self::T.': 표시 방식은 「카드」 · 「전체 화면 시트」 중 하나여야 합니다'], $form(['display' => 1]));
    }

    /** 단계 정의 검사 — 대화 실행 서비스 test/fixtures/form-steps-rules.json 과 같은 사례 파일. 「T」는 노드 이름, 「@DESC201」은 201자 안내 */
    public function test_step_rules_match_the_runtime_cases(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/form-steps-rules.json'), true);
        $fill = fn (array $cfg): array => json_decode(str_replace('"@DESC201"', '"'.str_repeat('나', 201).'"', (string) json_encode(['fields' => $cases['fields'], ...$cfg], JSON_UNESCAPED_UNICODE)), true);
        foreach ($cases['save'] as $c) {
            $this->assertSame($c['errors'], FormRules::errors($fill($c['cfg']), 'T'), $c['name']);
        }
        foreach ($cases['publish'] as $c) {
            $this->assertSame($c['errors'], FormRules::publishErrors($fill($c['cfg']), 'T'), $c['name']);
        }
    }
}
