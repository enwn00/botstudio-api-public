<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\Drafting\DraftFailed;
use App\Support\Drafting\DraftModel;
use App\Support\Drafting\ScenarioDrafter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** 말로 만들기 — 관리자가 쓴 문장으로 시나리오 초안 그래프를 만든다(언어 모델 + 서버 공개 검사). 저장하지 않고 돌려준다. */
class AiDraftController extends Controller
{
    use ReadsJsonBody;

    public function store(Request $request, Bot $bot): JsonResponse
    {
        if (! app()->bound(DraftModel::class)) {
            return response()->json(['message' => '언어 모델 키(ANTHROPIC_API_KEY)가 없어 말로 만들기를 쓸 수 없습니다.'], 503);
        }
        $body = $this->jsonBody($request);
        $prompt = trim($this->textField($body, 'prompt'));
        if ($prompt === '' || mb_strlen($prompt) > 2000) {
            $this->failWith('prompt', ['요청 문장을 1~2000자로 넣어 주세요.']);
        }
        $tools = $this->toArray($body->tools ?? []);

        try {
            $draft = app(ScenarioDrafter::class)->draft($bot, $prompt, $tools);
        } catch (DraftFailed $failed) {
            return response()->json(['message' => $failed->getMessage(), 'errors' => ['draft' => array_map(fn (array $l): string => $l[1], $failed->log)]], 422);
        } catch (\Throwable $error) {
            Log::warning('말로 만들기에서 언어 모델을 부르지 못했습니다.', ['error' => $error->getMessage(), 'type' => $error::class]);

            return response()->json(['message' => '언어 모델을 부르지 못했습니다. 잠시 뒤 다시 시도해 주세요.'], 502);
        }

        return response()->json(['data' => $draft]);
    }
}
