<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\AiBuilderSetting;
use App\Support\AiBuilderMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * AI 봇 만들기 설정 — Claude 키 넣기 · 지우기, 모드 고르기.
 * 키는 저장할 때 확인 호출을 하지 않는다(비용이 들고, 처음 쓸 때 오류를 보이면 된다). 응답 · 로그에는 끝 4자리만 나간다.
 */
class AiBuilderSettingsController extends Controller
{
    use ReadsJsonBody;

    public function __construct(private readonly AiBuilderMode $modes) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->modes->status()]);
    }

    /** 모드를 바꾸거나 키를 넣는다(보낸 칸만). 키 원문은 되돌려 주지 않는다 */
    public function update(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        $setting = AiBuilderSetting::current();
        if (property_exists($body, 'mode')) {
            if (! in_array($body->mode, AiBuilderMode::MODES, true)) {
                $this->failWith('mode', ['모드는 자동 · Claude · Ollama · 흉내 가운데 하나여야 합니다.']);
            }
            $setting->mode = $body->mode;
        }
        if (property_exists($body, 'key')) {
            $problem = AiBuilderMode::keyProblem($body->key);
            if ($problem !== '') {
                $this->failWith('key', [$problem]);
            }
            $key = trim((string) $body->key);
            $setting->anthropic_key = $key;
            $setting->key_last4 = substr($key, -4);
            $setting->key_saved_at = now();
        }
        $setting->save();
        if (property_exists($body, 'key')) {
            Log::info('AI 봇 만들기 키를 저장했습니다.', ['last4' => $setting->key_last4, 'user' => $request->user()?->getAuthIdentifier()]);
        }

        return response()->json(['data' => $this->modes->status()]);
    }

    public function destroyKey(Request $request): JsonResponse
    {
        $setting = AiBuilderSetting::current();
        if ($setting->getRawOriginal('anthropic_key') !== null) {
            $setting->update(['anthropic_key' => null, 'key_last4' => null, 'key_saved_at' => null]);
            Log::info('AI 봇 만들기 키를 지웠습니다.', ['user' => $request->user()?->getAuthIdentifier()]);
        }

        return response()->json(['data' => $this->modes->status()]);
    }
}
