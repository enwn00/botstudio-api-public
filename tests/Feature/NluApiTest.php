<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Support\ReleasePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NluApiTest extends TestCase
{
    use RefreshDatabase;

    /** 이 봇의 마지막 릴리스에 담긴 스냅샷 — 대화 실행 서비스로 나가는 내용 */
    private function releasedSnapshot(Bot $bot): object
    {
        return BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->firstOrFail()->snapshot;
    }

    /** @return array{name: string, desc: string, examples: list<array{text: string, trained: bool}>, slots: list<array{name: string, entity: string}>, answer: string} */
    private static function intent(string $name, array $examples = [], array $slots = [], string $answer = ''): array
    {
        return ['name' => $name, 'desc' => '', 'examples' => $examples, 'slots' => $slots, 'answer' => $answer];
    }

    /** @return array{id: string, name: string, desc: string, type: string, values: list<array{value: string, synonyms: list<string>}>, pattern: string} */
    private static function branchEntity(): array
    {
        return ['id' => 'branch', 'name' => '지점', 'desc' => '', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남']]], 'pattern' => ''];
    }

    public function test_new_example_is_saved_untrained_even_when_the_client_says_trained(): void
    {
        $bot = Bot::factory()->create(['intents' => [self::intent('예약 변경', [['text' => '예약 변경할게요', 'trained' => true]])]]);

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['intents' => [self::intent('예약 변경', [
            ['text' => '예약 변경할게요', 'trained' => true],
            ['text' => '예약 날짜 옮기고 싶어요', 'trained' => true],
        ])]]);

        $response->assertOk()
            ->assertJsonPath('data.intents.0.examples.0.trained', true)
            ->assertJsonPath('data.intents.0.examples.1.text', '예약 날짜 옮기고 싶어요')
            ->assertJsonPath('data.intents.0.examples.1.trained', false);
        $this->assertFalse($bot->fresh()->intents[0]['examples'][1]['trained']);
    }

    public function test_release_carries_only_trained_examples(): void
    {
        $bot = Bot::factory()->create(['intents' => [self::intent('예약 변경', [
            ['text' => '예약 변경할게요', 'trained' => true],
            ['text' => '예약 날짜 옮기고 싶어요', 'trained' => false],
        ])]]);

        app(ReleasePublisher::class)->sync($bot, 'test');

        $this->assertSame(['예약 변경할게요'], $this->releasedSnapshot($bot)->intents[0]->examples);
    }

    public function test_training_marks_every_example_trained_and_records_the_time(): void
    {
        $this->travelTo('2026-11-18 12:00:00');
        $bot = Bot::factory()->create(['intents' => [self::intent('예약 변경', [
            ['text' => '예약 변경할게요', 'trained' => true],
            ['text' => '예약 날짜 옮기고 싶어요', 'trained' => false],
        ])]]);

        $response = $this->postJson("/api/v1/bots/{$bot->id}/train");

        $response->assertOk()
            ->assertJsonPath('data.intents.0.examples.1.trained', true)
            ->assertJsonPath('data.nlu.trainedAt', '11/18 12:00');
        $this->assertTrue($bot->fresh()->intents[0]['examples'][1]['trained']);
        $this->assertCount(2, $this->releasedSnapshot($bot)->intents[0]->examples);
    }

    public function test_new_bot_starts_with_trained_examples(): void
    {
        $payload = ['name' => '새 봇', 'intents' => [self::intent('환불 요청', [['text' => '환불해 주세요', 'trained' => false]])], 'flows' => []];

        $response = $this->postJson('/api/v1/bots', $payload);

        $response->assertCreated()->assertJsonPath('data.intents.0.examples.0.trained', true);
        $this->assertTrue(Bot::findOrFail($response->json('data.id'))->intents[0]['examples'][0]['trained']);
    }

    public function test_update_returns_422_when_an_example_belongs_to_two_intents(): void
    {
        $bot = Bot::factory()->create();
        $intents = [
            self::intent('예약 변경', [['text' => '취소하고 싶어요', 'trained' => false]]),
            self::intent('환불 요청', [['text' => '취소하고 싶어요', 'trained' => false]]),
        ];

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['intents' => $intents]);

        $response->assertUnprocessable()->assertJsonFragment(['예시 「취소하고 싶어요」: 「예약 변경」 · 「환불 요청」 두 인텐트에 함께 들어 있습니다. 한 곳에만 두세요.']);
        $this->assertCount(1, $bot->fresh()->intents);
    }

    public function test_update_returns_422_when_a_slot_uses_an_unknown_entity(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['intents' => [self::intent('예약 변경', [], [['name' => 'branch', 'entity' => 'branch']])]]);

        $response->assertUnprocessable()->assertJsonFragment(['「예약 변경」의 슬롯 「branch」: 없는 엔터티(branch)를 가리킵니다.']);
        $this->assertSame([], $bot->fresh()->intents[0]['slots']);
    }

    public function test_slot_may_use_a_system_entity_or_one_saved_in_the_same_request(): void
    {
        $bot = Bot::factory()->create();
        $slots = [['name' => 'branch', 'entity' => 'branch'], ['name' => 'want_date', 'entity' => 'sys.date']];

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['entities' => [self::branchEntity()], 'intents' => [self::intent('예약 변경', [], $slots)]]);

        $response->assertOk()->assertJsonPath('data.intents.0.slots', $slots);
        $this->assertSame($slots, $bot->fresh()->intents[0]['slots']);
    }

    public function test_update_returns_422_when_removing_an_intent_that_starts_a_scenario(): void
    {
        $bot = Bot::factory()->create();
        Flow::factory()->for($bot)->create(['name' => '예약 변경 시나리오']);

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['intents' => []]);

        $response->assertUnprocessable()->assertJsonFragment(['「예약 변경」 인텐트로 시작하는 시나리오가 있어 지울 수 없습니다: 예약 변경 시나리오']);
        $this->assertSame('예약 변경', $bot->fresh()->intents[0]['name']);
    }

    public function test_entities_are_saved_cleaned_up_and_go_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();
        $entity = ['id' => 'branch', 'name' => ' 지점 ', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남', ' 강남 ', '', '강남점']]]];

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['entities' => [$entity]]);

        $expected = [['id' => 'branch', 'name' => '지점', 'desc' => '', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남']]], 'pattern' => '']];
        $response->assertOk()->assertJsonPath('data.entities', $expected);
        $this->assertSame($expected, $bot->fresh()->entities);
        $this->assertSame($expected, json_decode(json_encode($this->releasedSnapshot($bot)->entities), true));
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    #[DataProvider('invalidEntities')]
    public function test_update_returns_422_for_an_invalid_entity(array $entity, string $message): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['entities' => [$entity]]);

        $response->assertUnprocessable()->assertJsonFragment([$message]);
        $this->assertSame([], $bot->fresh()->entities);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidEntities(): array
    {
        return [
            'ID에 한글' => [['id' => '지점', 'name' => '지점', 'type' => 'list', 'values' => [['value' => '강남점']]], '엔터티 ID 「지점」: 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄만 쓸 수 있습니다.'],
            '값이 없는 목록' => [['id' => 'branch', 'name' => '지점', 'type' => 'list', 'values' => []], '「지점」: 값을 하나 이상 넣어 주세요.'],
            '한 낱말이 두 값에' => [['id' => 'branch', 'name' => '지점', 'type' => 'list', 'values' => [['value' => '강남점', 'synonyms' => ['강남']], ['value' => '강남역점', 'synonyms' => ['강남']]]], '「지점」: 「강남」 — 「강남점」 · 「강남역점」 두 값에 함께 들어 있습니다.'],
            '읽을 수 없는 정규식' => [['id' => 'reservation_no', 'name' => '예약번호', 'type' => 'regex', 'pattern' => 'R-(\\d{4}'], '「예약번호」: 정규식을 읽을 수 없습니다.'],
        ];
    }

    public function test_update_returns_422_when_removing_an_entity_that_a_slot_uses(): void
    {
        $bot = Bot::factory()->create([
            'entities' => [self::branchEntity()],
            'intents' => [self::intent('예약 변경', [], [['name' => 'branch', 'entity' => 'branch']])],
        ]);

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['entities' => []]);

        $response->assertUnprocessable()->assertJsonFragment(['「예약 변경」의 슬롯 「branch」: 없는 엔터티(branch)를 가리킵니다.']);
        $this->assertCount(1, $bot->fresh()->entities);
    }

    public function test_thresholds_are_saved_and_go_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['nlu' => ['ok' => 0.7, 'ask' => 0.5]]);

        $response->assertOk()->assertJsonPath('data.nlu.ok', 0.7)->assertJsonPath('data.nlu.ask', 0.5);
        $this->assertSame(0.7, $bot->fresh()->nlu['ok']);
        $this->assertSame(['ok' => 0.7, 'ask' => 0.5], (array) $this->releasedSnapshot($bot)->nlu);
    }

    public function test_update_returns_422_when_ask_threshold_is_not_below_ok(): void
    {
        $bot = Bot::factory()->create();

        $response = $this->patchJson("/api/v1/bots/{$bot->id}", ['nlu' => ['ok' => 0.5, 'ask' => 0.5]]);

        $response->assertUnprocessable()->assertJsonFragment(['되묻기 기준은 확신 기준보다 낮아야 합니다.']);
        $this->assertNull($bot->fresh()->nlu);
    }

    public function test_bot_without_saved_thresholds_gets_the_defaults(): void
    {
        Bot::factory()->create();

        $response = $this->getJson('/api/v1/bots');

        $response->assertOk()->assertJsonPath('data.0.nlu.ok', 0.6)->assertJsonPath('data.0.nlu.ask', 0.4);
    }

    public function test_refuse_mark_is_kept_only_when_on_and_needs_an_answer(): void
    {
        $bot = Bot::factory()->create(['intents' => [self::intent('답하지 않는 말', [['text' => '주식 추천해 줘', 'trained' => true]], [], '그건 안내할 수 없어요.')]]);
        $url = "/api/v1/bots/{$bot->id}";
        $refuse = [...self::intent('답하지 않는 말', [['text' => '주식 추천해 줘', 'trained' => true]], [], '그건 안내할 수 없어요.'), 'refuse' => true];

        $this->patchJson($url, ['intents' => [[...$refuse, 'answer' => '']]])->assertStatus(422)->assertJsonValidationErrors('intents');
        $this->patchJson($url, ['intents' => [$refuse]])->assertOk()->assertJsonPath('data.intents.0.refuse', true);
        $this->assertTrue($bot->fresh()->intents[0]['refuse']);
        app(ReleasePublisher::class)->sync($bot->fresh(), 'test');
        $this->assertTrue($this->releasedSnapshot($bot)->intents[0]->refuse);

        // 끄면(거짓 · 빠짐) 칸 자체를 두지 않는다 — 옛 인텐트와 같은 모양
        $this->patchJson($url, ['intents' => [[...$refuse, 'refuse' => false]]])->assertOk()->assertJsonMissingPath('data.intents.0.refuse');
        $this->assertArrayNotHasKey('refuse', $bot->fresh()->intents[0]);
    }
}
