<?php

namespace App\Models;

use Database\Factories\BotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array<string, mixed>|null $settings 챗봇 페이지 설정(스킨 · 인트로 · 도구). 비어 있으면 기본값
 * @property-read BotLogo|null $logo
 * @property list<mixed>|null $evals 평가 세트 — [문장, 기대] 목록
 */
class Bot extends Model
{
    /** @use HasFactory<BotFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'description', 'channels', 'created_on', 'intents', 'entities', 'nlu', 'contexts', 'evals', 'settings'];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'intents' => 'array',
            'entities' => 'array',
            'nlu' => 'array',
            'contexts' => 'array',
            'evals' => 'array',
            'settings' => 'array',
            'created_on' => 'date',
        ];
    }

    /** @return HasOne<BotLogo, $this> */
    public function logo(): HasOne
    {
        return $this->hasOne(BotLogo::class);
    }

    public function flows(): HasMany
    {
        return $this->hasMany(Flow::class)->orderBy('position')->orderBy('id');
    }

    /** 지식 문서(초안 · 공개본) */
    public function knowledgeDocs(): HasMany
    {
        return $this->hasMany(KnowledgeDoc::class)->orderBy('position')->orderBy('id');
    }

    public function publishes(): HasMany
    {
        return $this->hasMany(FlowPublish::class)->orderByDesc('published_at')->orderByDesc('id');
    }
}
