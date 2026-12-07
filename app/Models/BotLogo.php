<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 봇 로고 그림 하나 — data 는 base64. 모양(종류 · 가로세로 · 해시)은 봇 설정의 skin.logo 에도 있다.
 *
 * @property string $bot_id
 * @property string $type
 * @property string $hash
 * @property string $data
 */
class BotLogo extends Model
{
    protected $primaryKey = 'bot_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['bot_id', 'type', 'hash', 'data'];
}
