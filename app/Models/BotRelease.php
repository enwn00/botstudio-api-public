<?php

namespace App\Models;

use Database\Factories\BotReleaseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * 봇의 릴리스 하나 — 공개 스냅샷과 대화 실행 서비스로의 전달 상태.
 */
class BotRelease extends Model
{
    /** @use HasFactory<BotReleaseFactory> */
    use HasFactory;

    protected $fillable = ['bot_id', 'number', 'reason', 'content_hash', 'snapshot', 'delivered_at', 'attempts', 'last_error'];

    protected function casts(): array
    {
        // 스냅샷은 'object' 로 둔다 — 'array' 로 풀면 그래프의 빈 객체 {} 가 [] 로 바뀐다.
        return [
            'snapshot' => 'object',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * 아직 실행 서비스에 전달하지 못한 릴리스.
     *
     * @param  Builder<BotRelease>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('delivered_at');
    }
}
