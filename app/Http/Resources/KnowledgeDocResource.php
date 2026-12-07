<?php

namespace App\Http\Resources;

use App\Models\KnowledgeDoc;
use App\Support\DisplayTime;
use App\Support\KnowledgeChunker;
use App\Support\SaveRevision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 지식 문서 하나. id 는 봇 안의 doc_key 다(「문서 검색」 노드가 이 값을 가리킨다).
 * chunks 는 초안을 나눈 조각 수, live 는 고객에게 나가는 공개본이다(공개 전이면 null).
 *
 * @mixin KnowledgeDoc
 */
class KnowledgeDocResource extends JsonResource
{
    /**
     * @return array{id: string, title: string, body: string, chunks: int, dirty: bool, live: ?array{ver: int, title: string, at: string, chunks: int}, source: ?array{kind: string, url: ?string, name: ?string, at: string}, updated: string, rev: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->doc_key,
            'title' => $this->title,
            'body' => $this->body,
            'chunks' => count(KnowledgeChunker::chunks($this->doc_key, $this->title, $this->body)),
            'dirty' => $this->hasUnpublishedChanges(),
            'live' => $this->isPublished() ? [
                'ver' => $this->live_version,
                'title' => (string) $this->live_title,
                'at' => DisplayTime::short($this->live_at),
                'chunks' => count(KnowledgeChunker::chunks($this->doc_key, (string) $this->live_title, (string) $this->live_body)),
            ] : null,
            'source' => $this->source_kind === null ? null : [
                'kind' => $this->source_kind,
                'url' => $this->source_url,
                'name' => $this->source_name,
                'at' => DisplayTime::short($this->fetched_at),
            ],
            'updated' => DisplayTime::short($this->updated_at),
            'rev' => self::revOf($this->resource),
        ];
    }

    public static function revOf(KnowledgeDoc $doc): string
    {
        return SaveRevision::of($doc->title, $doc->body);
    }
}
