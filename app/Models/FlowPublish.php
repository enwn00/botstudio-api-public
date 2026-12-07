<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 시나리오 공개 이력 한 줄
 *
 * @property int $version
 * @property string $memo
 * @property object|null $graph 그 판의 그래프 — 이 칸을 넣기 전에 공개한 판은 null
 * @property Carbon|null $published_at
 */
class FlowPublish extends Model
{
    public $timestamps = false;

    protected $fillable = ['bot_id', 'flow_key', 'flow_name', 'version', 'memo', 'graph', 'published_at'];

    protected function casts(): array
    {
        // graph: 그 판의 그래프(object) — 이 칸을 넣기 전에 공개한 판은 null
        return ['published_at' => 'datetime', 'graph' => 'object'];
    }
}
