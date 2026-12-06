<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 버튼 선택 보기의 말로 고르기 필드(동의어 · 엔터티 값 · 설명 · 대답 표시 · 그 외 먼저) 저장 규칙 — rules.ts choiceCfgErrors 와 같은 문장 */
class ChoiceRulesApiTest extends TestCase
{
    use RefreshDatabase;

    private const T = '「결제」';

    /** @return array{0: Flow, 1: string} */
    private function flowWithBranches(): array
    {
        $flow = Flow::factory()->create();
        /** @var Bot $bot */
        $bot = Bot::query()->findOrFail($flow->bot_id);
        $bot->setAttribute('entities', [['id' => 'branch', 'name' => '지점', 'desc' => '', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남']], ['value' => '판교점', 'synonyms' => []]], 'pattern' => '']]);
        $bot->save();

        return [$flow, "/api/v1/bots/{$flow->bot_id}/flows/{$flow->flow_key}"];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function graph(array $options, array $more = []): array
    {
        return ['nodes' => [
            ['id' => 's', 'type' => 'start', 'title' => '시작', 'cfg' => ['intent' => '예약 변경'], 'x' => 0, 'y' => 0],
            ['id' => 'c', 'type' => 'choice', 'title' => '결제', 'cfg' => ['text' => '무엇으로 하실까요?', 'options' => $options, ...$more], 'x' => 0, 'y' => 0],
        ], 'edges' => []];
    }

    public function test_choice_options_with_synonyms_entity_value_and_answer_are_saved(): void
    {
        [, $url] = $this->flowWithBranches();
        $options = [
            ['label' => '신용카드', 'syn' => ['카드', '신카'], 'desc' => '카드로 결제'],
            ['label' => '서울 남쪽', 'entity' => ['id' => 'branch', 'value' => '강남점'], 'answer' => 'yes'],
            ['label' => '다음에', 'answer' => 'no'],
            ['label' => '옛 보기'],
        ];
        $this->putJson($url, ['graph' => self::graph($options, ['elseFirst' => true])])
            ->assertOk()
            ->assertJsonPath('data.graph.nodes.1.cfg.options.0.syn', ['카드', '신카'])
            ->assertJsonPath('data.graph.nodes.1.cfg.options.1.entity.value', '강남점')
            ->assertJsonPath('data.graph.nodes.1.cfg.elseFirst', true);
    }

    public function test_saving_refuses_bad_synonyms_entity_values_descriptions_and_answers_with_the_same_sentences_as_the_editor(): void
    {
        [, $url] = $this->flowWithBranches();
        $T = self::T;
        $options = [
            ['label' => '신용카드', 'syn' => ['카드', ...array_map(fn (int $i): string => "말{$i}", range(0, 9))]],
            ['label' => '체크카드', 'syn' => ['카 드', str_repeat('x', 31)], 'answer' => 'yes'],
            ['label' => '강남', 'entity' => ['id' => 'branch', 'value' => '강남점'], 'answer' => 'yes'],
            ['label' => '강남2', 'entity' => ['id' => 'branch', 'value' => '강남점'], 'desc' => str_repeat('ㄱ', 101)],
            ['label' => '없는 값', 'entity' => ['id' => 'branch', 'value' => '부산점'], 'answer' => 'maybe'],
        ];
        $response = $this->putJson($url, ['graph' => self::graph($options, ['elseFirst' => 'yes'])])->assertUnprocessable();
        $this->assertSame([
            "{$T} 보기 「신용카드」의 동의어는 10개까지입니다",
            "{$T} 보기 「체크카드」의 동의어 「".str_repeat('x', 31).'」: 1~30자로 적어 주세요',
            "{$T}: 「네」로 받는 보기는 하나만 둘 수 있습니다",
            "{$T}: 두 보기에 같은 엔터티 값(@지점=강남점)을 이었습니다",
            "{$T} 보기 「강남2」의 설명은 100자까지입니다",
            "{$T} 보기 「없는 값」: 봇에 없는 엔터티 값(@지점=부산점)을 이었습니다",
            "{$T} 보기 「없는 값」의 대답 표시는 「네」 · 「아니요」 중 하나만 고를 수 있습니다",
            "{$T}: 「신용카드」 · 「체크카드」 보기에 같은 말(「카드」)이 들어 있습니다",
            "{$T}: 「못 고른 말은 그 외로」 설정은 켜기 · 끄기만 됩니다",
        ], $response->json('errors.graph'));
    }

    public function test_skip_if_set_and_skip_text_are_saved_and_checked(): void
    {
        [, $url] = $this->flowWithBranches();
        $T = self::T;
        $options = [['label' => '빨강'], ['label' => '파랑']];
        $this->putJson($url, ['graph' => self::graph($options, ['skipIfSet' => true, 'skipText' => '{color} 으로 진행할게요.'])])
            ->assertOk()
            ->assertJsonPath('data.graph.nodes.1.cfg.skipIfSet', true)
            ->assertJsonPath('data.graph.nodes.1.cfg.skipText', '{color} 으로 진행할게요.');
        $response = $this->putJson($url, ['graph' => self::graph($options, ['skipIfSet' => 'on', 'skipText' => str_repeat('ㄱ', 201)])])->assertUnprocessable();
        $this->assertSame([
            "{$T}: 「이미 값이 있으면 묻지 않기」 설정은 켜기 · 끄기만 됩니다",
            "{$T}: 건너뛸 때 문구는 200자까지입니다",
        ], $response->json('errors.graph'));
    }

    public function test_entity_value_linked_from_a_choice_option_cannot_be_removed(): void
    {
        [$flow, $url] = $this->flowWithBranches();
        $this->putJson($url, ['graph' => self::graph([['label' => '서울 남쪽', 'entity' => ['id' => 'branch', 'value' => '강남점']], ['label' => '경기']])])->assertOk();
        $bot = "/api/v1/bots/{$flow->bot_id}";
        $only = fn (array $values): array => ['entities' => [['id' => 'branch', 'name' => '지점', 'type' => 'list', 'values' => $values]]];

        $this->patchJson($bot, $only([['value' => '판교점', 'synonyms' => []]]))
            ->assertUnprocessable()
            ->assertJsonFragment(["시나리오 「{$flow->name}」의 보기 「서울 남쪽」에 이은 엔터티 값(@지점=강남점)은 지울 수 없습니다"]);
        // 이은 값은 남기고 다른 값만 지우는 것은 된다
        $this->patchJson($bot, $only([['value' => '강남점', 'synonyms' => ['강남', '테헤란로점']]]))->assertOk();
    }
}
