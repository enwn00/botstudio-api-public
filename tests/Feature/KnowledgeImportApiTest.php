<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Support\KnowledgeImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 지식 문서 넣기 — PDF 와 웹 주소는 대화 실행 서비스가 글로 바꾸고, 설계 서비스는 초안으로 저장한다 */
class KnowledgeImportApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'example-internal-secret';

    private Bot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => self::SECRET]);
        $this->bot = Bot::factory()->create();
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->post("/api/v1/bots/{$this->bot->id}/knowledge/upload", ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_a_pdf_becomes_a_draft_with_a_heading_per_page(): void
    {
        Http::fake(['runtime.test/internal/knowledge/import-pdf' => Http::response(['title' => '이용 안내', 'body' => "## 1쪽\n\n주차는 지하 2층\n\n## 2쪽\n\n환불은 7일 안에", 'pages' => 2, 'truncated' => false])]);

        $this->upload(UploadedFile::fake()->createWithContent('guide.pdf', '%PDF-1.4 example'))->assertCreated()
            ->assertJsonPath('data.title', '이용 안내')
            ->assertJsonPath('data.chunks', 2)
            ->assertJsonPath('data.source.kind', 'pdf')
            ->assertJsonPath('data.source.name', 'guide.pdf')
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('meta.truncated', false);

        Http::assertSent(fn (ClientRequest $r): bool => $r->hasHeader('X-Internal-Secret', self::SECRET)
            && $r['fileName'] === 'guide.pdf' && base64_decode($r['data']) === '%PDF-1.4 example');
    }

    public function test_pdf_failures_come_back_as_sentences(): void
    {
        Http::fake(['runtime.test/*' => Http::response(['message' => 'PDF 에서 글을 찾지 못했습니다. 스캔한 그림 PDF 는 글자를 읽을 수 없습니다.'], 422)]);
        $this->upload(UploadedFile::fake()->createWithContent('scan.pdf', '%PDF-1.4'))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'PDF 에서 글을 찾지 못했습니다. 스캔한 그림 PDF 는 글자를 읽을 수 없습니다.');

        // 크기는 보내기 전에 막는다
        $this->upload(UploadedFile::fake()->create('big.pdf', KnowledgeImporter::PDF_MAX_KB + 1))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'PDF 는 10MB 까지 올릴 수 있습니다.');
        $this->upload(UploadedFile::fake()->create('big.md', 201))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', '.md · .txt 파일은 200KB 까지 올릴 수 있습니다.');
        Http::assertSentCount(1);
    }

    public function test_a_runtime_error_is_not_passed_on_as_it_is(): void
    {
        Http::fake(['runtime.test/*' => Http::response('', 500)]);
        $this->upload(UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4'))->assertUnprocessable()
            ->assertJsonPath('errors.file.0', '대화 실행 서비스가 받지 않았습니다(500).');
    }

    public function test_a_web_page_becomes_a_draft_and_can_be_fetched_again(): void
    {
        Http::fake(['runtime.test/internal/knowledge/import-url' => Http::sequence()
            ->push(['title' => '주차 안내', 'body' => "# 주차\n\n지하 2층", 'url' => 'https://example.com/parking', 'truncated' => false])
            ->push(['title' => '주차 안내(바뀜)', 'body' => "# 주차\n\n지하 3층", 'url' => 'https://example.com/parking', 'truncated' => true]),
            'runtime.test/*' => Http::response(['ok' => true]),
        ]);

        $key = $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/url", ['url' => ' https://example.com/parking '])->assertCreated()
            ->assertJsonPath('data.title', '주차 안내')
            ->assertJsonPath('data.source.kind', 'url')
            ->assertJsonPath('data.source.url', 'https://example.com/parking')
            ->json('data.id');
        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/{$key}/publish")->assertOk();

        // 다시 가져오기는 초안 본문만 바꾼다 — 제목 · 공개본은 그대로
        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/{$key}/refetch")->assertOk()
            ->assertJsonPath('data.title', '주차 안내')
            ->assertJsonPath('data.body', "# 주차\n\n지하 3층")
            ->assertJsonPath('data.dirty', true)
            ->assertJsonPath('data.live.ver', 1)
            ->assertJsonPath('meta.changed', true)
            ->assertJsonPath('meta.truncated', true);

        Http::assertSent(fn (ClientRequest $r): bool => ($r->data()['url'] ?? null) === 'https://example.com/parking');
    }

    public function test_web_addresses_are_checked_and_refusals_are_shown(): void
    {
        Http::fake(['runtime.test/*' => Http::response(['message' => '페이지를 가져오지 못했습니다: 내부 주소는 가져올 수 없습니다.'], 422)]);

        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/url", ['url' => 'file:///etc/passwd'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', 'http:// 또는 https:// 로 시작하는 주소(2000자까지)를 넣어 주세요.');
        Http::assertNothingSent();

        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/url", ['url' => 'http://10.0.0.1/admin'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', '페이지를 가져오지 못했습니다: 내부 주소는 가져올 수 없습니다.');
        $this->assertSame(0, $this->bot->knowledgeDocs()->count());
    }

    public function test_only_documents_from_a_web_page_can_be_fetched_again(): void
    {
        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge", ['id' => 'hand', 'title' => '직접 쓴 문서', 'body' => '본문'])->assertCreated()->assertJsonPath('data.source', null);
        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/hand/refetch")->assertUnprocessable()
            ->assertJsonPath('errors.url.0', '웹 주소에서 가져온 문서만 다시 가져올 수 있습니다.');
    }

    public function test_without_a_runtime_address_nothing_is_imported(): void
    {
        config(['services.runtime.url' => '']);
        $this->postJson("/api/v1/bots/{$this->bot->id}/knowledge/url", ['url' => 'https://example.com'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', '대화 실행 서비스 주소가 없어 가져올 수 없습니다.');
    }
}
