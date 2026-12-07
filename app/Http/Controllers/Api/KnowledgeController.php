<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\KnowledgeDocResource;
use App\Models\Bot;
use App\Models\Flow;
use App\Models\KnowledgeDoc;
use App\Support\GraphValidator;
use App\Support\KnowledgeChunker;
use App\Support\KnowledgeImporter;
use App\Support\ReleasePublisher;
use App\Support\SaveRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * 지식 문서 — 봇이 시나리오 밖의 질문에 근거로 쓰는 마크다운 문서.
 * 초안을 고치고 [공개]하면 공개본이 조각으로 나뉘어 릴리스에 실리고, 대화 실행 서비스가 그 조각에서 찾아 답한다.
 */
class KnowledgeController extends Controller
{
    use ReadsJsonBody;

    /** 올릴 수 있는 파일 크기(KB) */
    private const MAX_UPLOAD_KB = 200;

    public function index(Bot $bot): AnonymousResourceCollection
    {
        return KnowledgeDocResource::collection($bot->knowledgeDocs);
    }

    /** 새 문서(초안). id 를 주지 않으면 만든다. */
    public function store(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $doc = $this->create($bot, $body->id ?? null, $this->validTitle($body->title ?? ''), $this->validBody($body->body ?? ''));

        return (new KnowledgeDocResource($doc))->response()->setStatusCode(201);
    }

    /**
     * 파일을 올려 새 문서(초안)로 만든다.
     * .md · .txt 는 글 그대로(제목은 맨 위 # 제목, 없으면 파일 이름), .pdf 는 쪽마다 글을 뽑아 「## N쪽」 아래 둔다(제목은 문서 정보, 없으면 파일 이름).
     */
    public function upload(Request $request, Bot $bot, KnowledgeImporter $importer): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'extensions:md,txt,pdf']], [
            'file.required' => '올릴 파일을 골라 주세요.',
            'file.file' => '파일을 올리지 못했습니다. 크기가 너무 크면 나눠서 올려 주세요.',
            'file.extensions' => '.md · .txt · .pdf 파일만 올릴 수 있습니다.',
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $name = $file->getClientOriginalName();
        if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
            if ($file->getSize() > KnowledgeImporter::PDF_MAX_KB * 1024) {
                $this->failWith('file', ['PDF 는 '.(KnowledgeImporter::PDF_MAX_KB / 1024).'MB 까지 올릴 수 있습니다.']);
            }
            $got = $importer->pdf((string) file_get_contents($file->getRealPath()), $name);
            $doc = $this->create($bot, null, $this->validTitle(mb_substr($got['title'], 0, 80)), $this->validBody($got['body']), [
                'source_kind' => 'pdf', 'source_name' => mb_substr($name, 0, 200), 'fetched_at' => now(),
            ]);

            return $this->created($doc, $got['truncated']);
        }
        if ($file->getSize() > self::MAX_UPLOAD_KB * 1024) {
            $this->failWith('file', ['.md · .txt 파일은 '.self::MAX_UPLOAD_KB.'KB 까지 올릴 수 있습니다.']);
        }
        $text = (string) file_get_contents($file->getRealPath());
        if (! mb_check_encoding($text, 'UTF-8')) {
            $this->failWith('file', ['UTF-8 로 저장한 파일만 올릴 수 있습니다.']);
        }
        $text = preg_replace('/^\x{FEFF}/u', '', $text) ?? $text;
        $title = preg_match('/^#\s+(.+?)\s*$/mu', $text, $match) ? $match[1] : pathinfo($name, PATHINFO_FILENAME);
        $doc = $this->create($bot, null, $this->validTitle(mb_substr($title, 0, 80)), $this->validBody($text));

        return (new KnowledgeDocResource($doc))->response()->setStatusCode(201);
    }

    /** 웹 주소의 본문을 가져와 새 문서(초안)로 만든다. 나중에 [다시 가져오기]로 바뀐 내용을 받을 수 있다. */
    public function importUrl(Request $request, Bot $bot, KnowledgeImporter $importer): JsonResponse
    {
        $url = trim($this->textField($this->jsonBody($request), 'url'));
        if ($url === '' || mb_strlen($url) > 2000 || ! preg_match('#^https?://#i', $url)) {
            $this->failWith('url', ['http:// 또는 https:// 로 시작하는 주소(2000자까지)를 넣어 주세요.']);
        }
        $got = $importer->url($url);
        $doc = $this->create($bot, null, $this->validTitle(mb_substr($got['title'], 0, 80)), $this->validBody($got['body']), [
            'source_kind' => 'url', 'source_url' => mb_substr($got['url'], 0, 2000), 'fetched_at' => now(),
        ]);

        return $this->created($doc, $got['truncated']);
    }

    /** [다시 가져오기] — 웹 주소에서 가져온 문서의 초안 본문을 지금 페이지 내용으로 바꾼다. 제목 · 공개본은 그대로다. */
    public function refetch(Bot $bot, string $docKey, KnowledgeImporter $importer): KnowledgeDocResource
    {
        $doc = $this->findDoc($bot, $docKey);
        if ($doc->source_kind !== 'url' || $doc->source_url === null) {
            $this->failWith('url', ['웹 주소에서 가져온 문서만 다시 가져올 수 있습니다.']);
        }
        $got = $importer->url($doc->source_url);
        $doc->body = $this->validBody($got['body']);
        $doc->fetched_at = now();
        $doc->save();

        return (new KnowledgeDocResource($doc))->additional(['meta' => ['truncated' => $got['truncated'], 'changed' => $doc->wasChanged('body')]]);
    }

    private function created(KnowledgeDoc $doc, bool $truncated): JsonResponse
    {
        return (new KnowledgeDocResource($doc))->additional(['meta' => ['truncated' => $truncated]])->response()->setStatusCode(201);
    }

    /** [저장] — 초안의 제목 · 본문을 바꾼다. 공개본은 그대로다. */
    public function update(Request $request, Bot $bot, string $docKey): KnowledgeDocResource
    {
        $doc = $this->findDoc($bot, $docKey);
        $body = $this->jsonBody($request);
        SaveRevision::guard($body, KnowledgeDocResource::revOf($doc));
        if (property_exists($body, 'title')) {
            $doc->title = $this->validTitle($body->title);
        }
        if (property_exists($body, 'body')) {
            $doc->body = $this->validBody($body->body);
        }
        $doc->save();

        return new KnowledgeDocResource($doc);
    }

    /** [공개] — 초안을 공개본으로 만든다(번호를 올린다). 고객에게 나가는 내용이 바뀌므로 릴리스가 생긴다. */
    public function publish(Bot $bot, string $docKey, ReleasePublisher $releases): KnowledgeDocResource
    {
        $doc = $this->findDoc($bot, $docKey);
        if (KnowledgeChunker::chunks($doc->doc_key, $doc->title, $doc->body) === []) {
            $this->failWith('body', ['본문이 비어 있어 공개할 수 없습니다.']);
        }
        $doc->update([
            'live_title' => $doc->title,
            'live_body' => $doc->body,
            'live_version' => ($doc->live_version ?? 0) + 1,
            'live_at' => now(),
        ]);
        $releases->sync($bot, 'knowledge_published');

        return new KnowledgeDocResource($doc->fresh());
    }

    /** 지운다. 공개된 시나리오의 「문서 검색」 노드가 이 문서를 찾으면 막는다(고객 대화에서 근거가 사라지므로). */
    public function destroy(Bot $bot, string $docKey, ReleasePublisher $releases): JsonResponse
    {
        $doc = $this->findDoc($bot, $docKey);
        $users = $bot->flows->filter(fn (Flow $flow): bool => $flow->live_graph !== null && in_array($docKey, GraphValidator::docSources($flow->live_graph), true))->pluck('name')->all();
        if ($users !== []) {
            $this->failWith('id', ['공개된 시나리오의 「문서 검색」 노드가 이 문서를 찾고 있어 지울 수 없습니다: '.implode(', ', $users).'. 노드에서 이 문서를 빼고 공개한 뒤 지워 주세요.']);
        }
        $doc->delete();
        $releases->sync($bot, 'knowledge_deleted');

        return response()->json(['data' => ['deleted' => $docKey]]);
    }

    /** 초안을 나눈 조각 — 지식 화면에서 어떻게 나뉘는지 미리 본다. */
    public function chunks(Bot $bot, string $docKey): JsonResponse
    {
        $doc = $this->findDoc($bot, $docKey);

        return response()->json(['data' => KnowledgeChunker::chunks($doc->doc_key, $doc->title, $doc->body)]);
    }

    /** @param array<string, mixed> $source */
    private function create(Bot $bot, mixed $key, string $title, string $body, array $source = []): KnowledgeDoc
    {
        if ($key !== null && (! is_string($key) || ! preg_match(KnowledgeDoc::KEY_PATTERN, $key))) {
            $this->failWith('id', ['문서 키는 영문·숫자·밑줄 1~40자입니다.']);
        }
        $key ??= 'k'.Str::lower(Str::random(8));
        if ($bot->knowledgeDocs()->where('doc_key', $key)->exists()) {
            $this->failWith('id', ['이미 있는 문서 키입니다.']);
        }

        return KnowledgeDoc::create([
            'bot_id' => $bot->id,
            'doc_key' => $key,
            'title' => $title,
            'body' => $body,
            'position' => (int) $bot->knowledgeDocs()->max('position') + 1,
            ...$source,
        ]);
    }

    private function findDoc(Bot $bot, string $docKey): KnowledgeDoc
    {
        $doc = $bot->knowledgeDocs()->where('doc_key', $docKey)->first();
        abort_if($doc === null, 404, '문서를 찾을 수 없습니다.');

        return $doc;
    }

    private function validTitle(mixed $title): string
    {
        $title = trim((string) (is_string($title) ? $title : ''));
        if ($title === '' || mb_strlen($title) > 80) {
            $this->failWith('title', ['문서 제목은 1~80자로 넣어 주세요.']);
        }

        return $title;
    }

    private function validBody(mixed $body): string
    {
        if (! is_string($body)) {
            $this->failWith('body', ['본문은 글자여야 합니다.']);
        }
        if (mb_strlen($body) > KnowledgeDoc::MAX_BODY) {
            $this->failWith('body', ['본문은 '.number_format(KnowledgeDoc::MAX_BODY).'자까지 넣을 수 있습니다. 문서를 나눠 주세요.']);
        }

        return str_replace("\r\n", "\n", $body);
    }
}
