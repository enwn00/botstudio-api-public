<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * AI 봇 만들기 실행 하나에만 쓰는 짧은 토큰(AIB-26). 그 봇 하나 · 그 실행 하나에만 쓰고, 정한 시간이 지나거나 실행이 끝나면 못 쓴다.
 * 원문은 발급할 때 한 번만 돌려주고 해시만 저장한다.
 *
 * @property int $id
 * @property string $bot_id
 * @property string|null $run_id
 * @property string $token_hash
 * @property array{flows?: list<string>, docs?: list<string>}|null $made 이 실행이 새로 만든 시나리오 · 지식 문서 키
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 */
class AiAgentToken extends Model
{
    /** 토큰을 싣는 머리 */
    public const HEADER = 'X-AI-Agent-Token';

    /** 토큰이 사는 시간(분) — 한 번의 만들기(상한 40차례)보다 넉넉하게 */
    public const TTL_MINUTES = 120;

    protected $fillable = ['bot_id', 'run_id', 'token_hash', 'made', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['made' => 'array', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /**
     * 새 토큰을 만든다. 돌려받은 원문은 대화 실행 서비스에 넘기고 어디에도 남기지 않는다.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(Bot $bot): array
    {
        $plain = 'aib_'.Str::random(48);
        $token = self::query()->create([
            'bot_id' => $bot->id,
            'token_hash' => hash('sha256', $plain),
            'made' => ['flows' => [], 'docs' => []],
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        return [$token, $plain];
    }

    /** 쓸 수 있는 토큰(만료 · 회수되지 않은 것) */
    public static function findUsable(string $plain): ?self
    {
        if (! preg_match('/^aib_[A-Za-z0-9]{48}$/', $plain)) {
            return null;
        }
        $token = self::query()->where('token_hash', hash('sha256', $plain))->first();

        return $token !== null && $token->revoked_at === null && $token->expires_at->isFuture() ? $token : null;
    }

    /** 이 실행이 만든 것인가 */
    public function made(string $kind, string $key): bool
    {
        return in_array($key, $this->made[$kind] ?? [], true);
    }

    public function remember(string $kind, string $key): void
    {
        $made = $this->made ?? [];
        $made[$kind] = array_values(array_unique([...($made[$kind] ?? []), $key]));
        $this->made = $made;
        $this->save();
    }

    public function revoke(): void
    {
        $this->revoked_at = now();
        $this->save();
    }
}
