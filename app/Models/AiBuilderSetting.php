<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * AI 봇 만들기 설정(한 줄). anthropic_key 는 앱 키로 암호화해 저장하고, 응답 · 로그에는 끝 4자리(key_last4)만 쓴다.
 *
 * @property int $id
 * @property string|null $anthropic_key 풀린 키 — 모델 밖으로 내보내지 않는다(hidden)
 * @property string|null $key_last4
 * @property Carbon|null $key_saved_at
 * @property string $mode auto · claude · ollama · mock
 */
class AiBuilderSetting extends Model
{
    protected $fillable = ['anthropic_key', 'key_last4', 'key_saved_at', 'mode'];

    /** 배열 · JSON 으로 바꿀 때 키가 실수로 나가지 않게 */
    protected $hidden = ['anthropic_key'];

    protected function casts(): array
    {
        return ['anthropic_key' => 'encrypted', 'key_saved_at' => 'datetime'];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate(['id' => 1], ['mode' => 'auto']);
    }
}
