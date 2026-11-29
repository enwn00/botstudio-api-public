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

    public function test_publish_rules(): void
    {
        $this->assertSame([self::T.'에 입력 항목이 없습니다'], FormRules::publishErrors(['fields' => []], self::T));
        $this->assertSame([self::T.' 「이름」에 보기가 없습니다'], FormRules::publishErrors(['fields' => [$this->field(['type' => 'radio', 'options' => []])]], self::T));
    }
}
