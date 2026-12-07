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

    /** 여러 개 고르기 — runtime test/form-multi.test.ts 와 같은 사례 · 같은 문장 */
    public function test_checkbox_rules_match_the_runtime_sentences(): void
    {
        $colors = $this->field(['key' => 'colors', 'label' => '색상', 'type' => 'checkbox', 'min' => 2, 'max' => 3, 'choices' => [
            ['value' => 'red', 'label' => '빨강'], ['value' => 'blue', 'label' => '파랑'], ['value' => 'green', 'label' => '초록'], ['value' => 'yellow', 'label' => '노랑'],
        ]]);
        $T = self::T;
        $this->assertSame([], FormRules::errors(['fields' => [$colors]], $T));
        $this->assertSame([], FormRules::errors(['fields' => [[...$colors, 'max' => null]]], $T), '최대를 비우면 제한 없음');
        $this->assertSame(["{$T} 「색상」: 여러 개 고르기 항목의 값에는 쉼표를 쓸 수 없습니다"], FormRules::errors(['fields' => [[...$colors, 'choices' => [...$colors['choices'], ['value' => 'a,b', 'label' => '섞음, 여러 색']]]]], $T));
        $this->assertSame(["{$T} 「색상」의 최소 개수는 0~보기 수(4개)입니다"], FormRules::errors(['fields' => [[...$colors, 'min' => 5, 'max' => null]]], $T));
        $this->assertSame(["{$T} 「색상」의 최대 개수는 1~보기 수(4개)이고, 비우면 제한이 없습니다"], FormRules::errors(['fields' => [[...$colors, 'max' => 0]]], $T));
        $this->assertSame(["{$T} 「색상」의 최소 개수가 최대 개수보다 큽니다"], FormRules::errors(['fields' => [[...$colors, 'min' => 3, 'max' => 2]]], $T));
        $this->assertTrue($this->has(['fields' => [$colors, $this->field(['key' => 'colors_count', 'label' => '개수'])]], '「colors_count」가 겹칩니다'));
        $this->assertSame(["{$T} 「색상」에 보기가 없습니다"], FormRules::publishErrors(['fields' => [[...$colors, 'choices' => []]]], $T));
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
        $this->assertContains('「폼」 「지역」은 선택 · 날짜 항목만 API 로 불러올 수 있습니다', $errors([[...$region, 'type' => 'text']]));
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

    public function test_success_condition_and_keep_rules_match_the_runtime_sentences(): void
    {
        $region = $this->field(['key' => 'region', 'label' => '지역', 'type' => 'select', 'source' => ['tool' => 'sample_regions', 'inputs' => [], 'list' => 'regions', 'value' => 'code', 'label' => 'name']]);
        $with = fn (array $patch): array => [[...$region, 'source' => [...$region['source'], ...$patch]]];
        $errors = fn (array $fields, ?array $check = null): array => FormRules::errors(['fields' => $fields, ...($check ? ['check' => $check] : [])], '「폼」');
        $path = '「폼」 「지역」의 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 100자까지입니다(예: data.items)';
        $dup = fn (string $k): string => "「폼」의 저장 이름 「{$k}」가 겹칩니다";

        $this->assertSame([], $errors($with(['ok' => ['path' => 'result.code', 'value' => '0'], 'keep' => [['path' => 'tel', 'key' => 'region_tel']]])));
        $this->assertSame([], $errors($with(['ok' => ['path' => '', 'value' => ''], 'keep' => []])), '비운 성공 조건 · 빈 목록은 옛 설정과 같다');
        $this->assertContains('「폼」 「지역」의 성공 조건 값을 적어 주세요(경로를 비우면 2xx 이고 목록이 배열이면 성공)', $errors($with(['ok' => ['path' => 'result.code', 'value' => '']])));
        $this->assertContains('「폼」 「지역」의 성공 조건 값은 100자까지입니다', $errors($with(['ok' => ['path' => 'a', 'value' => str_repeat('x', 101)]])));
        $this->assertContains($path, $errors($with(['ok' => ['path' => 'a b', 'value' => '1']])));
        $this->assertContains($path, $errors($with(['keep' => [['path' => 'a..b', 'key' => 'k']]])));
        $eleven = array_map(fn (int $i): array => ['path' => 'a', 'key' => "k{$i}"], range(0, 10));
        $this->assertContains('「폼」 「지역」에서 함께 저장할 값은 10개까지입니다', $errors($with(['keep' => $eleven])));
        $this->assertContains('「폼」 「지역」에서 함께 저장할 값 「tel」의 경로가 비어 있습니다', $errors($with(['keep' => [['path' => '', 'key' => 'tel']]])));
        foreach (['Tel', 'sys_tel', ''] as $key) {
            $this->assertContains("「폼」 「지역」에서 함께 저장할 이름 「{$key}」은 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄이어야 합니다(sys_ 제외)", $errors($with(['keep' => [['path' => 'a', 'key' => $key]]])), $key);
        }
        $this->assertContains($dup('code'), $errors([$this->field(['key' => 'code', 'label' => '쿠폰 번호']), ...$with(['keep' => [['path' => 'a', 'key' => 'code']]])]));
        $this->assertContains($dup('region_label'), $errors($with(['keep' => [['path' => 'a', 'key' => 'region_label']]])));
        $this->assertContains($dup('tel'), $errors($with(['keep' => [['path' => 'a', 'key' => 'tel'], ['path' => 'b', 'key' => 'tel']]])));
        $this->assertContains($dup('region_label2'), $errors([...$with(['keep' => [['path' => 'a', 'key' => 'region_label2']]]), $this->field(['key' => 'region_label2'])]));
        $this->assertContains($dup('tel'), $errors($with(['keep' => [['path' => 'a', 'key' => 'tel']]]), ['tool' => 'sample_coupon', 'inputs' => [], 'pass' => ['path' => '', 'value' => ''], 'map' => [['path' => 'x', 'key' => 'tel']]]));
    }

    public function test_api_date_and_address_search_rules_match_the_runtime_sentences(): void
    {
        $branch = $this->field(['key' => 'branch', 'label' => '지점', 'type' => 'radio', 'choices' => [['value' => 'GN', 'label' => '강남점']]]);
        $day = fn (array $patch = []): array => $this->field(['key' => 'when', 'label' => '날짜', 'type' => 'date', 'parent' => 'branch',
            'source' => ['tool' => 'days', 'inputs' => ['지점' => 'branch'], 'list' => 'list', 'value' => 'd', 'label' => '', 'dateFormat' => 'YYYY.MM.DD', ...$patch]]);
        $home = $this->field(['key' => 'home', 'label' => '주소', 'type' => 'address', 'search' => ['tool' => 'sample_address', 'input' => '검색어', 'list' => 'results', 'road' => 'road', 'zip' => 'zip', 'sub' => 'jibun']]);
        $search = fn (array $patch, string $type = 'address'): array => [[...$home, 'type' => $type, 'search' => [...$home['search'], ...$patch]]];
        $errors = fn (array $fields): array => FormRules::errors(['fields' => $fields], '「폼」');
        $path = '「폼」 「주소」의 주소 찾기 응답 경로는 점으로 이은 영문 · 숫자 · 밑줄 100자까지입니다(예: results.road)';

        $this->assertSame([], $errors([$branch, $day()]));
        $this->assertSame([], $errors([$home]));
        $this->assertContains('「폼」 「날짜」의 날짜 형식은 YYYY-MM-DD · YYYYMMDD · YYYY.MM.DD · YYYY/MM/DD 중 하나여야 합니다', $errors([$branch, $day(['dateFormat' => 'DD.MM.YYYY'])]));
        $this->assertContains('「폼」 「날짜」은 선택 · 날짜 항목만 API 로 불러올 수 있습니다', $errors([[...$day(), 'type' => 'text', 'parent' => '']]));
        $this->assertContains('「폼」 「주소」은 주소 항목만 주소 찾기를 쓸 수 있습니다', $errors($search([], 'text')));
        $this->assertContains('「폼」 「주소」의 주소 찾기 도구를 골라 주세요', $errors($search(['tool' => ''])));
        $this->assertContains('「폼」 「주소」의 주소 찾기 검색어를 넣을 도구 입력을 골라 주세요', $errors($search(['input' => ''])));
        $this->assertContains($path, $errors($search(['road' => ''])));
        $this->assertContains($path, $errors($search(['sub' => 'a..b'])));
        $this->assertContains($path, $errors($search(['ok' => ['path' => 'a b', 'value' => '1']])));
        $this->assertContains('「폼」 「주소」의 주소 찾기 성공 조건 값을 적어 주세요(경로를 비우면 2xx 이고 목록이 배열이면 성공)', $errors($search(['ok' => ['path' => 'result', 'value' => '']])));
        $this->assertContains('「폼」 「주소」의 주소 찾기 성공 조건 값은 100자까지입니다', $errors($search(['ok' => ['path' => 'result', 'value' => str_repeat('x', 101)]])));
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

    /** 폼 안 목록 · 본인인증 검사 — 대화 실행 서비스 test/fixtures/form-list-idv-rules.json 과 같은 사례 파일. 「T」는 노드 이름 */
    public function test_list_and_idv_rules_match_the_runtime_cases(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/form-list-idv-rules.json'), true);
        foreach ($cases['save'] as $c) {
            $this->assertSame($c['errors'], FormRules::errors($c['cfg'], 'T'), $c['name']);
        }
        foreach ($cases['publish'] as $c) {
            $this->assertSame($c['errors'], FormRules::publishErrors($c['cfg'], 'T'), $c['name']);
        }
    }
}
