<?php

namespace Tests\Unit\Support;

use App\Support\GraphValidator;
use App\Support\SetRules;
use PHPUnit\Framework\TestCase;

/** 값 설정 여러 줄 · 들어갈 때 비우기(4-CTX)의 저장 규칙 */
class SetRulesTest extends TestCase
{
    /** 대화 실행 서비스 test/fixtures/set-rules.json · 관리자 앱 test/fixtures/set-rules.json 과 같은 사례 파일. 「T」는 노드 이름 */
    public function test_errors_match_the_shared_cases(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/set-rules.json'))->cases;
        foreach ($cases as $case) {
            $this->assertSame($case->errors, SetRules::errors($case->node, '「T」'), $case->name);
        }
        foreach (json_decode((string) file_get_contents(__DIR__.'/set-rules.json'))->startSlots as $case) {
            $this->assertSame($case->warning, SetRules::startSlotWarning($case->node, '「T」', $case->slots), $case->name);
        }
    }

    public function test_save_errors_include_the_set_lines_and_the_entry_clear_but_not_the_old_shape(): void
    {
        $graph = json_decode((string) json_encode(['nodes' => [
            ['id' => 's', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '문의']],
            ['id' => 'old', 'type' => 'set', 'title' => '옛 값', 'cfg' => ['key' => '', 'value' => '']],
            ['id' => 'v', 'type' => 'set', 'title' => '값', 'cfg' => ['lines' => [['op' => 'clear', 'keys' => []]]]],
            ['id' => 'm', 'type' => 'message', 'title' => '안내', 'cfg' => ['text' => ''], 'clear' => ['scope' => 'flow']],
        ], 'edges' => []]));
        $this->assertSame(['「값」 1번째 줄: 비울 이름을 고르세요'], GraphValidator::saveErrors($graph));
    }
}
