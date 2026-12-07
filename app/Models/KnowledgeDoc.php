<?php

namespace App\Models;

use Database\Factories\KnowledgeDocFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 지식 문서 하나. 초안(title · body)을 고치고 [공개]하면 공개본(live_*)이 된다. 고객에게는 공개본만 나간다.
 * source_* 는 PDF · 웹 주소에서 가져온 문서의 출처다(웹 주소면 [다시 가져오기]에 쓴다). 직접 쓴 문서는 비어 있다.
 *
 * @property Carbon|null $live_at
 * @property string|null $source_kind
 * @property string|null $source_url
 * @property string|null $source_name
 * @property Carbon|null $fetched_at
 */
class KnowledgeDoc extends Model
{
    /** @use HasFactory<KnowledgeDocFactory> */
    use HasFactory;

    /** 문서 키 — 영문 · 숫자 · 밑줄 1~40자 */
    public const KEY_PATTERN = '/^[A-Za-z0-9_]{1,40}$/';

    /** 본문 최대 길이(글자). 이보다 긴 문서는 나눠서 올린다 */
    public const MAX_BODY = 100_000;

    protected $fillable = ['bot_id', 'doc_key', 'title', 'body', 'live_title', 'live_body', 'live_version', 'live_at', 'position', 'source_kind', 'source_url', 'source_name', 'fetched_at'];

    protected function casts(): array
    {
        return ['live_at' => 'datetime', 'fetched_at' => 'datetime'];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }

    /** @param Builder<KnowledgeDoc> $query */
    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('live_version');
    }

    public function isPublished(): bool
    {
        return $this->live_version !== null;
    }

    /** 초안이 공개본과 다른가(공개한 적이 없으면 다르다) */
    public function hasUnpublishedChanges(): bool
    {
        return ! $this->isPublished() || $this->title !== $this->live_title || $this->body !== $this->live_body;
    }
}
