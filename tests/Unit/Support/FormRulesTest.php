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

    public function test_publish_rules(): void
    {
        $this->assertSame([self::T.'에 입력 항목이 없습니다'], FormRules::publishErrors(['fields' => []], self::T));
        $this->assertSame([self::T.' 「이름」에 보기가 없습니다'], FormRules::publishErrors(['fields' => [$this->field(['type' => 'radio', 'options' => []])]], self::T));
    }
}
