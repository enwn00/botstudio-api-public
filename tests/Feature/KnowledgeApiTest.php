<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Models\Flow;
use App\Models\KnowledgeDoc;
use Database\Factories\FlowFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** 지식 문서 — 초안 · 공개 · 릴리스에 싣기 · 「문서 검색」 노드와의 관계 */
class KnowledgeApiTest extends TestCase
{
    use RefreshDatabase;

    private const MARKDOWN = "# 환불 규정\n\n## 제2조 취소 수수료\n24시간 전까지는 무료로 취소할 수 있습니다.\n\n## 제3조 환불 방법\n결제한 수단으로 돌려드립니다.";

    /** 「문서 검색」 노드 하나가 $sources 에서 찾는 그래프 */
    private function docGraph(array $sources): object
    {
        $graph = FlowFactory::startOnlyGraph();
        $graph->nodes[] = (object) ['id' => 'n2', 'type' => 'doc', 'title' => '문서에서 찾기', 'cfg' => (object) ['sources' => $sources, 'threshold' => 0.75], 'x' => 300, 'y' => 60];
        $graph->edges[] = (object) ['id' => 'e1', 'from' => 'n1', 'port' => '다음', 'to' => 'n2'];

        return $graph;
    }

    private function latestSnapshot(Bot $bot): array
    {
        return json_decode(json_encode(BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->firstOrFail()->snapshot), true);
    }

    public function test_a_new_document_is_a_draft_until_it_is_published(): void
    {
        $bot = Bot::factory()->create();

        $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['id' => 'refund', 'title' => '환불 규정', 'body' => self::MARKDOWN])
            ->assertCreated()
            ->assertJsonPath('data.id', 'refund')
            ->assertJsonPath('data.chunks', 2)
            ->assertJsonPath('data.dirty', true)
            ->assertJsonPath('data.live', null);

        $this->assertSame(0, BotRelease::query()->count(), '초안만으로는 고객에게 나가는 내용이 바뀌지 않는다');
    }

    public function test_publishing_puts_the_chunks_in_a_new_release(): void
    {
        $bot = Bot::factory()->create();
        $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['id' => 'refund', 'title' => '환불 규정', 'body' => self::MARKDOWN]);

        $this->postJson("/api/v1/bots/{$bot->id}/knowledge/refund/publish")
            ->assertOk()->assertJsonPath('data.live.ver', 1)->assertJsonPath('data.dirty', false);

        $knowledge = $this->latestSnapshot($bot)['knowledge'];
        $this->assertSame([['id' => 'refund', 'title' => '환불 규정', 'ver' => 1]], $knowledge['docs']);
        $this->assertSame(['환불 규정 › 제2조 취소 수수료', '환불 규정 › 제3조 환불 방법'], array_column($knowledge['chunks'], 'heading'));
        $this->assertSame('refund#1', $knowledge['chunks'][0]['id']);
        $this->assertSame(64, strlen($knowledge['chunks'][0]['hash']));
    }

    public function test_editing_the_draft_does_not_change_what_customers_get(): void
    {
        $bot = Bot::factory()->create();
        // 공개본은 덮어쓴 본문이 아니라 공장 기본값으로 만들어지므로 둘 다 넣는다
        KnowledgeDoc::factory()->published()->create(['bot_id' => $bot->id, 'doc_key' => 'refund', 'body' => self::MARKDOWN, 'live_body' => self::MARKDOWN]);

        $this->putJson("/api/v1/bots/{$bot->id}/knowledge/refund", ['body' => "## 새 조항\n고치는 중"])
            ->assertOk()->assertJsonPath('data.dirty', true)->assertJsonPath('data.live.chunks', 2);

        $this->postJson("/api/v1/bots/{$bot->id}/release/deliver");
        $this->assertSame('24시간 전까지는 무료로 취소할 수 있습니다.', $this->latestSnapshot($bot)['knowledge']['chunks'][0]['text']);
    }

    public function test_unpublished_documents_are_not_in_the_release(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->published()->create(['bot_id' => $bot->id, 'doc_key' => 'live_one']);
        KnowledgeDoc::factory()->create(['bot_id' => $bot->id, 'doc_key' => 'draft_one']);

        $this->postJson("/api/v1/bots/{$bot->id}/release/deliver");

        $this->assertSame(['live_one'], array_column($this->latestSnapshot($bot)['knowledge']['docs'], 'id'));
    }

    public function test_an_empty_document_cannot_be_published(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $bot->id, 'doc_key' => 'empty', 'body' => "## 제목만\n\n"]);

        $this->postJson("/api/v1/bots/{$bot->id}/knowledge/empty/publish")->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_uploading_markdown_takes_the_title_from_the_first_heading(): void
    {
        $bot = Bot::factory()->create();
        $file = UploadedFile::fake()->createWithContent('rules.md', "\u{FEFF}".self::MARKDOWN);

        $this->post("/api/v1/bots/{$bot->id}/knowledge/upload", ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.title', '환불 규정')->assertJsonPath('data.chunks', 2);

        $this->assertStringStartsWith('# 환불 규정', KnowledgeDoc::query()->firstOrFail()->body, '파일 앞의 BOM 은 뺀다');
    }

    public function test_only_utf8_markdown_or_text_files_can_be_uploaded(): void
    {
        $bot = Bot::factory()->create();

        $this->post("/api/v1/bots/{$bot->id}/knowledge/upload", ['file' => UploadedFile::fake()->createWithContent('rules.pdf', '%PDF-1.4')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post("/api/v1/bots/{$bot->id}/knowledge/upload", ['file' => UploadedFile::fake()->createWithContent('rules.txt', "\xB0\xA1\xB3\xAA")], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.file.0', 'UTF-8 로 저장한 파일만 올릴 수 있습니다.');
    }

    public function test_a_document_used_by_a_published_doc_node_cannot_be_deleted(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->published()->create(['bot_id' => $bot->id, 'doc_key' => 'refund']);
        Flow::factory()->create(['bot_id' => $bot->id, 'name' => '자주 묻는 질문', 'live_version' => 1, 'live_graph' => $this->docGraph(['refund'])]);

        $this->deleteJson("/api/v1/bots/{$bot->id}/knowledge/refund")->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->assertSame(1, KnowledgeDoc::query()->count());
    }

    public function test_deleting_a_published_document_removes_it_from_the_next_release(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->published()->create(['bot_id' => $bot->id, 'doc_key' => 'refund']);
        $this->postJson("/api/v1/bots/{$bot->id}/release/deliver");

        $this->deleteJson("/api/v1/bots/{$bot->id}/knowledge/refund")->assertOk();

        $this->assertSame([], $this->latestSnapshot($bot)['knowledge']['docs']);
    }

    public function test_publishing_a_doc_node_that_points_at_a_missing_or_unpublished_document_is_refused(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $bot->id, 'doc_key' => 'draft_only']);
        $flow = Flow::factory()->create(['bot_id' => $bot->id, 'flow_key' => 'faq', 'graph' => $this->docGraph(['draft_only', 'nope'])]);

        $this->postJson("/api/v1/bots/{$bot->id}/flows/faq/publish", ['memo' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('errors.graph.0', '「문서에서 찾기」: 찾을 문서 「draft_only」가 없거나 아직 공개되지 않았습니다. 지식 화면에서 문서를 공개하거나 노드에서 빼 주세요')
            ->assertJsonCount(2, 'errors.graph');

        $this->postJson("/api/v1/bots/{$bot->id}/knowledge/draft_only/publish")->assertOk();
        $flow->update(['graph' => $this->docGraph(['draft_only'])]);
        $this->postJson("/api/v1/bots/{$bot->id}/flows/faq/publish", ['memo' => ''])->assertOk();
    }

    public function test_the_chunk_preview_shows_how_the_draft_is_split(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $bot->id, 'doc_key' => 'refund', 'title' => '환불 규정', 'body' => self::MARKDOWN]);

        $this->getJson("/api/v1/bots/{$bot->id}/knowledge/refund/chunks")
            ->assertOk()->assertJsonPath('data.1.heading', '환불 규정 › 제3조 환불 방법');
    }

    public function test_keys_and_titles_are_checked(): void
    {
        $bot = Bot::factory()->create();
        KnowledgeDoc::factory()->create(['bot_id' => $bot->id, 'doc_key' => 'taken']);

        $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['id' => 'taken', 'title' => '제목', 'body' => ''])->assertJsonValidationErrors('id');
        $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['id' => 'bad key', 'title' => '제목', 'body' => ''])->assertJsonValidationErrors('id');
        $this->postJson("/api/v1/bots/{$bot->id}/knowledge", ['title' => '  ', 'body' => ''])->assertJsonValidationErrors('title');
        $this->getJson("/api/v1/bots/{$bot->id}/knowledge/nope/chunks")->assertNotFound();
    }
}
