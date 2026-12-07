<?php

namespace App\Models;

use Database\Factories\FlowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Flow extends Model
{
    /** @use HasFactory<FlowFactory> */
    use HasFactory;

    /** 일반 = 인텐트로 시작하는 시나리오, 모듈 = 다른 시나리오가 불러 쓰는 흐름, 나머지 = 봇이 정해진 때 부르는 기본 흐름 */
    public const KINDS = ['일반', '모듈', '시작', '폴백', '상담사', '이벤트'];

    /** 인텐트로 시작하는 시나리오 */
    public const SCENARIO = '일반';

    public const MODULE = '모듈';

    public const SYSTEM_KINDS = ['시작', '폴백', '상담사'];

    protected $fillable = ['bot_id', 'flow_key', 'name', 'customer_name', 'kind', 'active', 'archived', 'graph', 'live_version', 'live_name', 'live_customer_name', 'live_graph', 'live_at', 'position'];

    protected function casts(): array
    {
        // 그래프는 'object' 로 둔다 — 'array' 로 풀면 빈 객체 {} 가 [] 로 바뀌어 프론트의 cfg·inputs 가 깨진다.
        return [
            'active' => 'boolean',
            'archived' => 'boolean',
            'graph' => 'object',
            'live_graph' => 'object',
            'live_at' => 'datetime',
        ];
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }
}
