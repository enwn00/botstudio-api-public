<?php

namespace Tests\Unit\Support;

use App\Support\BotNlu;
use PHPUnit\Framework\TestCase;

/**
 * 인텐트 · 엔터티 · 추론 기준의 모양 맞추기와 검사 — HTTP 없이 본다. 저장이 이 결과로 막히는 것은 NluApiTest 가 본다.
 */
class BotNluTest extends TestCase
{
    /** @return array<string, mixed> */
    private function listEntity(string $id, array $values): array
    {
        return ['id' => $id, 'name' => $id.' 이름', 'type' => 'list', 'values' => $values, 'pattern' => ''];
    }

    public function test_thresholds_fall_back_to_defaults_for_missing_or_non_numeric_values(): void
    {
        $this->assertSame(['ok' => 0.6, 'ask' => 0.4, 'trainedAt' => null], BotNlu::thresholds(null));
        $this->assertSame(['ok' => 0.8, 'ask' => 0.4, 'trainedAt' => '2026-11-19T10:00:00+09:00'], BotNlu::thresholds(['ok' => '0.8', 'ask' => 'x', 'trainedAt' => '2026-11-19T10:00:00+09:00']));
    }

    public function test_threshold_errors_cover_range_and_order(): void
    {
        $range = ['확신 기준과 되묻기 기준은 0보다 크고 1 이하인 숫자로 넣어 주세요.'];

        $this->assertSame([], BotNlu::thresholdErrors(['ok' => 0.7, 'ask' => 0.3]));
        $this->assertSame($range, BotNlu::thresholdErrors(['ok' => 1.2, 'ask' => 0.3]));
        $this->assertSame($range, BotNlu::thresholdErrors(['ok' => 0.7, 'ask' => 0]));
        $this->assertSame($range, BotNlu::thresholdErrors(['ok' => 0.7]));
        $this->assertSame(['되묻기 기준은 확신 기준보다 낮아야 합니다.'], BotNlu::thresholdErrors(['ok' => 0.5, 'ask' => 0.5]));
    }

    public function test_normalized_entities_trim_values_and_drop_empty_or_repeated_synonyms(): void
    {
        $entities = BotNlu::normalizeEntities([[
            'id' => ' branch ', 'name' => ' 지점 ', 'values' => [['value' => ' 강남점 ', 'synonyms' => ['강남', ' 강남 ', '', '강남점', 7]]],
        ], 'not an entity']);

        $this->assertSame([
            ['id' => 'branch', 'name' => '지점', 'desc' => '', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남', '7']]], 'pattern' => ''],
            ['id' => '', 'name' => '', 'desc' => '', 'type' => 'list', 'values' => [], 'pattern' => ''],
        ], $entities);
    }

    public function test_echo_hide_is_kept_only_when_turned_on(): void
    {
        $entities = BotNlu::normalizeEntities([
            ['id' => 'phone4', 'name' => '휴대폰 뒤 4자리', 'type' => 'regex', 'pattern' => '[0-9]{4}', 'echoHide' => true],
            ['id' => 'media', 'name' => '매체 코드', 'type' => 'regex', 'pattern' => 'AD[0-9]+', 'echoHide' => 'yes'],
        ]);

        $this->assertTrue($entities[0]['echoHide'] ?? false);
        $this->assertArrayNotHasKey('echoHide', $entities[1]);
    }

    public function test_entity_errors_name_each_problem(): void
    {
        $entities = BotNlu::normalizeEntities([
            $this->listEntity('Branch', [['value' => '강남점', 'synonyms' => []]]),
            $this->listEntity('room', [['value' => '1층', 'synonyms' => ['저층']], ['value' => '2층', 'synonyms' => ['저층']], ['value' => '1층', 'synonyms' => []]]),
            $this->listEntity('room', []),
            ['id' => 'code', 'name' => '코드', 'type' => 'regex', 'pattern' => '(['],
            ['id' => 'kind', 'name' => '종류', 'type' => 'tree'],
        ]);

        $this->assertSame([
            '엔터티 ID 「Branch」: 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄만 쓸 수 있습니다.',
            '「room 이름」: 「저층」 — 「1층」 · 「2층」 두 값에 함께 들어 있습니다.',
            '「room 이름」: 대표값 「1층」 — 두 번 들어 있습니다.',
            '엔터티 ID가 겹칩니다: room',
            '「room 이름」: 값을 하나 이상 넣어 주세요.',
            '「코드」: 정규식을 읽을 수 없습니다.',
            '「종류」: 종류는 목록(list)이나 정규식(regex)이어야 합니다.',
        ], BotNlu::entityErrors($entities));
    }

    public function test_new_examples_start_untrained_and_stored_ones_keep_their_state(): void
    {
        $stored = [['name' => '예약 변경', 'examples' => [['text' => '예약 바꿀래요', 'trained' => true], ['text' => '시간 변경', 'trained' => false]]]];
        $sent = [['name' => '예약 변경', 'examples' => [['text' => '예약 바꿀래요', 'trained' => false], ['text' => '시간 변경', 'trained' => true], '새 예시', ' ', '새 예시']]];

        $intents = BotNlu::normalizeIntents($sent, $stored);

        $this->assertSame([
            ['text' => '예약 바꿀래요', 'trained' => true],
            ['text' => '시간 변경', 'trained' => false],
            ['text' => '새 예시', 'trained' => false],
        ], $intents[0]['examples']);
    }

    public function test_intent_errors_name_each_problem(): void
    {
        $intents = BotNlu::normalizeIntents([
            ['name' => '', 'examples' => []],
            ['name' => '예약', 'examples' => ['안녕'], 'slots' => [['name' => 'Branch', 'entity' => 'branch'], ['name' => 'when', 'entity' => 'sys.date']]],
            ['name' => '환불', 'examples' => ['안녕', str_repeat('가', 201)], 'answer' => str_repeat('나', 501)],
            ['name' => '예약', 'examples' => []],
        ]);

        $this->assertSame([
            '인텐트 이름은 1~40자로 넣어 주세요.',
            '「예약」의 슬롯 이름 「Branch」: 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄만 쓸 수 있습니다.',
            '「예약」의 슬롯 「Branch」: 없는 엔터티(branch)를 가리킵니다.',
            '예시 「안녕」: 「예약」 · 「환불」 두 인텐트에 함께 들어 있습니다. 한 곳에만 두세요.',
            '「환불」: 예시 문장은 200자까지 넣을 수 있습니다.',
            '「환불」: 간편 답변은 500자까지 넣을 수 있습니다.',
            '인텐트 이름이 겹칩니다: 예약',
        ], BotNlu::intentErrors($intents, []));
    }

    public function test_training_marks_every_example_and_chat_export_keeps_only_trained_ones(): void
    {
        $stored = [['name' => '예약', 'examples' => [['text' => '가', 'trained' => true], ['text' => '나', 'trained' => false]], 'slots' => [], 'answer' => '']];

        $trained = BotNlu::train($stored);
        $forChat = BotNlu::forChat($stored);

        $this->assertSame([['text' => '가', 'trained' => true], ['text' => '나', 'trained' => true]], $trained[0]['examples']);
        $this->assertSame([['text' => '가', 'trained' => true]], $forChat[0]['examples']);
    }
}
