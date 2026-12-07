<?php

namespace App\Support;

use App\Models\AiBuilderSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;

/**
 * AI 봇 만들기의 키와 모드.
 * 고른 모드가 auto 면 — 키가 있으면 Claude, 없으면 Ollama 가 켜져 있을 때 Ollama, 아니면 흉내.
 * Claude · Ollama 를 직접 골랐는데 쓸 수 없으면 쓰지 않고(다른 모드로 몰래 바꾸지 않는다) 까닭을 알린다.
 * 키는 runtime 내부 요청의 머리(X-AI-Key)로만 넘기고, 그 밖에는 끝 4자리만 쓴다.
 */
final class AiBuilderMode
{
    public const MODES = ['auto', 'claude', 'ollama', 'mock'];

    public const LABELS = ['claude' => 'Claude', 'ollama' => 'Ollama(이 컴퓨터)', 'mock' => '흉내(시험용, 모델을 부르지 않음)'];

    /** runtime 에 넘길 때 쓰는 머리 이름 — runtime 은 이 머리를 로그에서 가린다 */
    public const KEY_HEADER = 'X-AI-Key';

    public function __construct(private readonly RuntimeClient $runtime) {}

    /** 저장된 키를 푼다. 앱 키가 바뀌어 풀 수 없으면 없는 것으로 본다 */
    public static function key(AiBuilderSetting $setting): ?string
    {
        $cipher = $setting->getRawOriginal('anthropic_key');
        if (! is_string($cipher) || $cipher === '') {
            return null;
        }
        try {
            $key = Crypt::decryptString($cipher);
        } catch (DecryptException) {
            return null;
        }

        return $key !== '' ? $key : null;
    }

    /** 키를 넣을 수 있는 모양인지 — 맞으면 빈 글, 아니면 고칠 말(키 원문은 말에 넣지 않는다) */
    public static function keyProblem(mixed $key): string
    {
        if (! is_string($key) || trim($key) === '') {
            return 'Claude API 키를 넣어 주세요.';
        }
        $key = trim($key);
        if (! str_starts_with($key, 'sk-ant-')) {
            return 'Claude API 키는 sk-ant- 로 시작합니다. Claude 콘솔에서 만든 키를 넣어 주세요.';
        }
        if (strlen($key) < 20 || strlen($key) > 300 || ! preg_match('/^[A-Za-z0-9_\-]+$/', $key)) {
            return '키의 모양이 맞지 않습니다. 앞뒤 빈칸 없이 키 전체를 붙여 넣어 주세요.';
        }

        return '';
    }

    /**
     * 지금 상태 — 화면에 보이는 것. 키 원문은 없다.
     *
     * @return array{mode: string, effective: ?string, effectiveLabel: string, note: string, key: array{saved: bool, last4: ?string, savedAt: ?string, unreadable: bool}, ollama: array{on: bool, model: ?string}, limits: ?array{maxTokensPerCall: int, maxToolRounds: int, maxTotalTokens: int}}
     */
    public function status(): array
    {
        $setting = AiBuilderSetting::current();
        $key = self::key($setting);
        $unreadable = $key === null && $setting->getRawOriginal('anthropic_key') !== null;
        ['ollama' => $ollama, 'limits' => $limits] = $this->runtimeStatus();
        [$effective, $note] = self::resolve($setting->mode, $key !== null, $ollama['on']);
        if ($unreadable) {
            $note = '저장된 키를 풀 수 없습니다(서버의 앱 키가 바뀐 것 같습니다). 키를 다시 넣어 주세요. '.$note;
        }

        return [
            'mode' => $setting->mode,
            'effective' => $effective,
            'effectiveLabel' => $effective === null ? '쓸 수 없음' : self::LABELS[$effective],
            'note' => trim($note),
            'key' => ['saved' => $key !== null, 'last4' => $key !== null ? $setting->key_last4 : null, 'savedAt' => $key !== null ? DisplayTime::short($setting->key_saved_at) : null, 'unreadable' => $unreadable],
            'ollama' => $ollama,
            // 새 실행에 붙는 한도 — 실행 보기의 limits 와 같은 값. runtime 에 닿지 않으면 null
            'limits' => $limits,
        ];
    }

    /**
     * 고른 모드와 상황으로 실제 모드를 정한다
     *
     * @return array{0: ?string, 1: string}
     */
    public static function resolve(string $mode, bool $hasKey, bool $ollamaOn): array
    {
        return match ($mode) {
            'claude' => $hasKey ? ['claude', ''] : [null, 'Claude 를 골랐지만 키가 없습니다. 키를 넣거나 모드를 바꿔 주세요.'],
            'ollama' => $ollamaOn ? ['ollama', 'Ollama 로 만든 봇의 품질은 아직 재지 않았습니다.'] : [null, 'Ollama 를 골랐지만 이 컴퓨터의 Ollama 에 닿지 않습니다. Ollama 를 켜거나 모드를 바꿔 주세요.'],
            'mock' => ['mock', '흉내 모드는 정해 둔 대본만 돌립니다(시험용).'],
            default => $hasKey ? ['claude', '키가 있어 Claude 를 씁니다.'] : ($ollamaOn
                ? ['ollama', '키가 없어 이 컴퓨터의 Ollama 를 씁니다. Ollama 로 만든 봇의 품질은 아직 재지 않았습니다.']
                : ['mock', '키가 없고 Ollama 도 꺼져 있어 흉내 모드로 돕니다(시험용).']),
        };
    }

    /**
     * runtime 에 묻는다 — Ollama 가 켜져 있는지와 새 실행의 한도. runtime 이 없거나 답이 없으면 꺼짐 · 한도 null
     *
     * @return array{ollama: array{on: bool, model: ?string}, limits: ?array{maxTokensPerCall: int, maxToolRounds: int, maxTotalTokens: int}}
     */
    private function runtimeStatus(): array
    {
        $none = ['ollama' => ['on' => false, 'model' => null], 'limits' => null];
        if (! $this->runtime->configured()) {
            return $none;
        }
        try {
            $response = $this->runtime->request(3)->get($this->runtime->url().'/internal/ai-builder/status');
        } catch (ConnectionException) {
            return $none;
        }
        if (! $response->successful()) {
            return $none;
        }

        return [
            'ollama' => ['on' => (bool) $response->json('ollama.on', false), 'model' => is_string($response->json('ollama.model')) ? $response->json('ollama.model') : null],
            'limits' => self::limits($response->json('limits')),
        ];
    }

    /**
     * runtime 이 준 한도에서 세 값만 — 하나라도 양의 정수가 아니면 null
     *
     * @return ?array{maxTokensPerCall: int, maxToolRounds: int, maxTotalTokens: int}
     */
    private static function limits(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $limits = [];
        foreach (['maxTokensPerCall', 'maxToolRounds', 'maxTotalTokens'] as $name) {
            if (! is_int($raw[$name] ?? null) || $raw[$name] < 1) {
                return null;
            }
            $limits[$name] = $raw[$name];
        }

        return $limits;
    }

    /**
     * runtime 내부 요청에 실을 머리 — 쓸 모드가 Claude 일 때만 키가 들어간다
     *
     * @return array<string, string>
     */
    public static function runtimeHeaders(string $effective, AiBuilderSetting $setting): array
    {
        $key = $effective === 'claude' ? self::key($setting) : null;

        return $key === null ? [] : [self::KEY_HEADER => $key];
    }
}
