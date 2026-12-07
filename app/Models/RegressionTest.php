<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 대화 단위 회귀 시험 하나 — body 는 { start: 시작 입력값, steps: [{ input, expect: { say, nodes } }] }
 *
 * @property int $id
 * @property string $bot_id
 * @property string $name
 * @property \stdClass $body 받은 JSON 모양 그대로(빈 묶음 {} 를 지킨다)
 * @property Carbon|null $updated_at
 */
class RegressionTest extends Model
{
    protected $fillable = ['bot_id', 'name', 'body'];

    protected function casts(): array
    {
        return ['body' => 'object'];
    }
}
