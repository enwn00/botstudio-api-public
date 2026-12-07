<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\AiAgentToken;
use App\Models\AiBuilderSetting;
use App\Models\Bot;
use App\Support\AiBuilderMode;
use App\Support\RuntimeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * AI 봇 만들기 실행 — 관리자가 시작하면 실행 하나에만 쓰는 토큰을 발급하고(AIB-26), 대화 실행 서비스에 실행을 맡긴다.
 * 키는 Claude 모드일 때만 내부 요청 머리로 넘기고, 토큰 원문은 저장하지 않는다. 실행이 끝난 것을 읽으면 토큰을 회수한다.
 */
class AiBuilderRunController extends Controller
{
    use ReadsJsonBody;

    private const RUN_ID = '/^[a-f0-9]{32}$/';

    public function __construct(private readonly RuntimeClient $runtime) {}

    public function store(Request $request, Bot $bot, AiBuilderMode $modes): JsonResponse
    {
        $body = $this->jsonBody($request);
        $prompt = trim($this->textField($body, 'prompt'));
        if ($prompt === '' || mb_strlen($prompt) > 2000) {
            $this->failWith('prompt', ['요청 문장을 1~2000자로 넣어 주세요.']);
        }
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 AI 봇 만들기를 쓸 수 없습니다.'], 503);
        }
        $status = $modes->status();
        $mode = $status['effective'];
        if ($mode === null) {
            return response()->json(['message' => $status['note']], 422);
        }
        if ($mode === 'ollama') {
            return response()->json(['message' => 'Ollama 모드는 아직 준비 중입니다. 모드를 Claude 나 흉내로 바꿔 주세요.'], 422);
        }
        [$token, $plain] = AiAgentToken::issue($bot);
        try {
            $response = $this->runtime->request(10)
                ->withHeaders(AiBuilderMode::runtimeHeaders($mode, AiBuilderSetting::current()))
                ->post($this->runtime->url().'/internal/ai-builder/runs', [
                    'botId' => $bot->id,
                    'prompt' => $prompt,
                    'mode' => $mode,
                    'agent' => ['url' => rtrim((string) config('services.ai_agent.url'), '/'), 'token' => $plain],
                ]);
        } catch (ConnectionException $exception) {
            $token->revoke();
            Log::warning('AI 봇 만들기 실행을 대화 실행 서비스에 맡기지 못했습니다.', ['error' => $exception->getMessage()]);

            return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.'], 503);
        }
        if (! $response->successful()) {
            $token->revoke();

            return $this->runtimeFailed($response);
        }
        $token->run_id = (string) $response->json('id');
        $token->save();

        return response()->json(['data' => ['id' => $token->run_id, 'mode' => $mode, 'modeLabel' => AiBuilderMode::LABELS[$mode]]], 202);
    }

    public function show(Bot $bot, string $runId): JsonResponse
    {
        $response = $this->runtimeRun($bot, $runId, 'get');
        if ($response instanceof JsonResponse) {
            return $response;
        }
        $run = (array) $response->json();
        if (($run['botId'] ?? null) !== $bot->id) {
            return response()->json(['message' => '없는 실행 기록입니다.'], 404);
        }
        if (($run['status'] ?? '') === 'ended') {
            AiAgentToken::query()->where('bot_id', $bot->id)->where('run_id', $runId)->whereNull('revoked_at')->get()->each->revoke();
        }

        return response()->json(['data' => $run]);
    }

    public function stop(Bot $bot, string $runId): JsonResponse
    {
        $found = AiAgentToken::query()->where('bot_id', $bot->id)->where('run_id', $runId)->exists();
        if (! $found) {
            return response()->json(['message' => '없는 실행 기록입니다.'], 404);
        }
        $response = $this->runtimeRun($bot, $runId, 'stop');

        return $response instanceof JsonResponse ? $response : response()->json(['data' => $response->json()]);
    }

    private function runtimeRun(Bot $bot, string $runId, string $what): Response|JsonResponse
    {
        if (! preg_match(self::RUN_ID, $runId)) {
            return response()->json(['message' => '없는 실행 기록입니다.'], 404);
        }
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않았습니다.'], 503);
        }
        try {
            $url = $this->runtime->url()."/internal/ai-builder/runs/{$runId}";
            $response = $what === 'stop' ? $this->runtime->postJson("/internal/ai-builder/runs/{$runId}/stop", []) : $this->runtime->request()->get($url);
        } catch (ConnectionException) {
            return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다.'], 503);
        }

        return $response->successful() ? $response : $this->runtimeFailed($response);
    }

    private function runtimeFailed(Response $response): JsonResponse
    {
        $status = $response->serverError() ? 502 : $response->status();

        return response()->json(['message' => (string) $response->json('message', "대화 실행 서비스가 받지 않았습니다({$response->status()}).")], $status);
    }
}
