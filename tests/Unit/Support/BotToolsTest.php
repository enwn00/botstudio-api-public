<?php

namespace Tests\Unit\Support;

use App\Support\BotSettings;
use App\Support\GraphValidator;
use PHPUnit\Framework\TestCase;

/**
 * 관리자가 등록하는 API 도구의 정리 · 검사와, 시나리오 공개 때 쓰는 필수 입력 — HTTP 없이 본다.
 */
class BotToolsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function tool(array $over = []): array
    {
        return array_merge([
            'id' => 'shop_search', 'name' => '상품 검색', 'desc' => '', 'method' => 'get',
            'url' => 'http://host.docker.internal:8411/products?q={검색어}',
            'inputs' => [['label' => '검색어', 'req' => true]],
            'outputs' => [['key' => 'products', 'label' => '상품 목록', 'type' => 'list', 'path' => 'items', 'idPath' => 'no', 'columns' => [['key' => 'name', 'label' => '상품명']]]],
        ], $over);
    }

    public function test_a_valid_tool_has_no_errors_and_is_normalized(): void
    {
        $this->assertSame([], BotSettings::toolErrors([$this->tool()]));
        $tool = BotSettings::normalizeTools([$this->tool()])[0];
        $this->assertSame('GET', $tool['method']);
        $this->assertSame('no', $tool['outputs'][0]['idPath']);
        $this->assertArrayNotHasKey('raw', $tool, '원본 보내기는 켠 도구에만 둔다');
        $this->assertTrue(BotSettings::normalizeTools([$this->tool(['raw' => true])])[0]['raw']);
        $this->assertArrayNotHasKey('raw', BotSettings::normalizeTools([$this->tool(['raw' => 'yes'])])[0], '참 · 거짓만 받는다');
    }

    public function test_url_must_be_http_and_slots_must_match_inputs(): void
    {
        $errors = BotSettings::toolErrors([$this->tool(['url' => 'ftp://x/{없는입력}'])]);
        $this->assertTrue((bool) array_filter($errors, fn (string $e): bool => str_contains($e, 'http://')));
        $this->assertTrue((bool) array_filter($errors, fn (string $e): bool => str_contains($e, '{없는입력}')));
    }

    public function test_ids_must_be_unique_and_not_a_sample_tool(): void
    {
        $this->assertNotSame([], BotSettings::toolErrors([$this->tool(), $this->tool()]));
        $this->assertNotSame([], BotSettings::toolErrors([$this->tool(['id' => 'member_find'])]));
    }

    public function test_list_output_needs_columns(): void
    {
        $errors = BotSettings::toolErrors([$this->tool(['outputs' => [['key' => 'products', 'label' => '목록', 'type' => 'list', 'path' => 'items', 'columns' => []]]])]);
        $this->assertTrue((bool) array_filter($errors, fn (string $e): bool => str_contains($e, '칸')));
    }

    public function test_required_inputs_of_bot_tools_are_checked_on_publish(): void
    {
        $this->assertSame(['shop_search' => ['검색어']], GraphValidator::botToolInputs(['tools' => [$this->tool()]]));
        $graph = (object) ['nodes' => [
            (object) ['id' => 's', 'type' => 'start', 'title' => '시작', 'x' => 0, 'y' => 0, 'cfg' => (object) ['intent' => '']],
            (object) ['id' => 't', 'type' => 'tool', 'title' => '검색', 'x' => 100, 'y' => 0, 'cfg' => (object) ['part' => 'shop_search', 'inputs' => (object) []]],
        ], 'edges' => [(object) ['id' => 'e', 'from' => 's', 'port' => '다음', 'to' => 't']]];
        $this->assertSame([], GraphValidator::structureErrors($graph));
        $errors = GraphValidator::publishErrors($graph, 'f1', '모듈', [], [], null, GraphValidator::botToolInputs(['tools' => [$this->tool()]]));
        $this->assertTrue((bool) array_filter($errors, fn (string $e): bool => str_contains($e, '「검색어」')));
        $unknown = GraphValidator::publishErrors($graph, 'f1', '모듈', [], [], null, []);
        $this->assertTrue((bool) array_filter($unknown, fn (string $e): bool => str_contains($e, 'API 도구가 없습니다')));
    }
}
