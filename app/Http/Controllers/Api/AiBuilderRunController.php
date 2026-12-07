<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\AiAgentToken;
use App\Models\AiBuilderSetting;
use App\Models\Bot;
use App\Models\KnowledgeDoc;
use App\Support\AiBuilderMode;
use App\Support\RuntimeClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * AI 봇 만들기 대화 창의 중계(AIB-11 ~ 15) — 관리자 화면은 여기만 부르고, 실행은 대화 실행 서비스(runtime)가 한다.
 * 실행 하나에 토큰 하나(AIB-26). 차례가 돌 때만 쓸 수 있게 시작 · 이어 가기마다 원문을 새로 바꿔 넘기고, 돌지 않는 실행을 읽으면 회수한다.
 * 계획 확인(confirm)은 토큰에 확인 표시를 남긴다 — 그 전에는 도구 경로의 쓰기가 막힌다(AIB-12).
 * 키는 Claude 모드일 때만 내부 요청 머리로 넘기고, 토큰 원문은 저장하지 않는다. 계약: docs/AI_봇만들기_대화창_계약.md
 */
class AiBuilderRunController extends Controller
{
    use ReadsJsonBody;

    private const RUN_ID = '/^[a-f0-9]{32}$/';

    private const MATERIALS_MAX = 10;

    public function __construct(private readonly RuntimeClient $runtime) {}

    /** 이 봇의 최근 실행 — 창을 다시 열 때 이어 볼 것을 찾는다 */
    public function index(Bot $bot): JsonResponse
    {
        if (! $this->runtime->configured()) {
            return $this->notConfigured();
        }
        try {
            $response = $this->runtime->request()->get($this->runtime->url().'/internal/ai-builder/bots/'.rawurlencode($bot->id).'/runs', ['limit' => 20]);
        } catch (ConnectionException) {
            return $this->unreachable();
        }
        if (! $response->successful()) {
            return $this->runtimeFailed($response);
        }

        return response()->json(['data' => array_values((array) $response->json('runs', []))]);
    }

    public function store(Request $request, Bot $bot, AiBuilderMode $modes): JsonResponse
    {
        $body = $this->jsonBody($request);
        $prompt = trim($this->textField($body, 'prompt'));
        if ($prompt === '' || mb_strlen($prompt) > 2000) {
            $this->failWith('prompt', ['요청 문장을 1~2000자로 넣어 주세요.']);
        }
        $materials = $this->materials($bot, $body);
        if (! $this->runtime->configured()) {
            return $this->notConfigured();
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
                    'materials' => $materials,
                    'agent' => $this->agentLink($plain),
                ]);
        } catch (ConnectionException $exception) {
            $token->revoke();
            Log::warning('AI 봇 만들기 실행을 대화 실행 서비스에 맡기지 못했습니다.', ['error' => $exception->getMessage()]);

            return $this->unreachable();
        }
        if (! $response->successful()) {
            $token->revoke();

            return $this->runtimeFailed($response);
        }
        $token->run_id = (string) $response->json('id');
        $token->save();

        return response()->json(['data' => [
            'id' => $token->run_id, 'mode' => $mode, 'modeLabel' => AiBuilderMode::LABELS[$mode],
            'limits' => $this->limitsOf($token->run_id),
        ]], 202);
    }

    /** 진행 보기(AIB-13) — after 보다 뒤의 진행 줄만. 돌지 않는 실행이면 토큰을 회수한다 */
    public function show(Request $request, Bot $bot, string $runId): JsonResponse
    {
        $after = max(0, (int) $request->query('after', '0'));
        $run = $this->readRun($bot, $runId, $after);
        if ($run instanceof JsonResponse) {
            return $run;
        }
        if (($run['status'] ?? '') !== 'running') {
            $this->tokens($bot, $runId)->whereNull('revoked_at')->get()->each->revoke();
        }

        return response()->json(['data' => $run]);
    }

    /** [이대로 만들기](AIB-12) — 확인 표시를 남기고 만들기를 이어 가게 한다 */
    public function confirm(Bot $bot, string $runId): JsonResponse
    {
        $run = $this->readRun($bot, $runId, 0);
        if ($run instanceof JsonResponse) {
            return $run;
        }
        if (($run['status'] ?? '') !== 'waiting' || ($run['phase'] ?? '') !== 'planning' || empty($run['plan'])) {
            return response()->json(['message' => '확인할 계획이 없습니다(도는 중이거나 이미 확인했거나 끝난 실행입니다).'], 409);
        }

        return $this->continueRun($bot, $runId, $run, ['kind' => 'confirm'], confirm: true);
    }

    /** [고쳐 줘] · 이어 말하기 — 확인 전이면 계획을 다시 세우고, 만들기 뒤면 이어서 고친다 */
    public function message(Request $request, Bot $bot, string $runId): JsonResponse
    {
        $body = $this->jsonBody($request);
        $text = trim($this->textField($body, 'text'));
        if ($text === '' || mb_strlen($text) > 2000) {
            $this->failWith('text', ['말을 1~2000자로 넣어 주세요.']);
        }
        $materials = $this->materials($bot, $body);
        $run = $this->readRun($bot, $runId, 0);
        if ($run instanceof JsonResponse) {
            return $run;
        }
        if (($run['status'] ?? '') !== 'waiting') {
            return response()->json(['message' => '지금은 말을 받을 수 없습니다(도는 중이거나 끝난 실행입니다).'], 409);
        }

        return $this->continueRun($bot, $runId, $run, ['kind' => 'message', 'text' => $text, 'materials' => $materials]);
    }

    /** [멈추기](AIB-14) — 도는 중이면 지금 차례가 끝나면 멈추고, 기다리는 중이면 바로 닫는다. 저장한 초안은 남는다 */
    public function stop(Bot $bot, string $runId): JsonResponse
    {
        if (! preg_match(self::RUN_ID, $runId) || ! $this->tokens($bot, $runId)->exists()) {
            return $this->missing();
        }
        if (! $this->runtime->configured()) {
            return $this->notConfigured();
        }
        try {
            $response = $this->runtime->postJson("/internal/ai-builder/runs/{$runId}/stop", []);
        } catch (ConnectionException) {
            return $this->unreachable();
        }

        return $response->successful() ? response()->json(['data' => $response->json()]) : $this->runtimeFailed($response);
    }

    /**
     * 이어 가기 — 토큰 원문을 새로 바꿔 넘긴다(확인이면 확인 표시도). 실패하면 토큰을 회수하고 확인 표시를 되돌린다.
     *
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $payload
     */
    private function continueRun(Bot $bot, string $runId, array $run, array $payload, bool $confirm = false): JsonResponse
    {
        $token = $this->tokens($bot, $runId)->latest('id')->first();
        if ($token === null) {
            return $this->missing();
        }
        $mode = (string) ($run['mode'] ?? '');
        if ($mode === 'claude' && AiBuilderMode::key(AiBuilderSetting::current()) === null) {
            return response()->json(['message' => 'Claude 모드로 시작한 실행인데 저장된 키가 없습니다. 키를 넣은 뒤 이어 가세요.'], 422);
        }
        $before = $token->confirmed_at;
        if ($confirm) {
            $token->confirmed_at = now();
        }
        $plain = $token->rotate();
        try {
            $response = $this->runtime->request(10)
                ->withHeaders($mode === 'claude' ? AiBuilderMode::runtimeHeaders('claude', AiBuilderSetting::current()) : [])
                ->post($this->runtime->url()."/internal/ai-builder/runs/{$runId}/continue", [...$payload, 'agent' => $this->agentLink($plain)]);
        } catch (ConnectionException) {
            $token->confirmed_at = $before;
            $token->revoke();

            return $this->unreachable();
        }
        if (! $response->successful()) {
            $token->confirmed_at = $before;
            $token->revoke();

            return $this->runtimeFailed($response);
        }

        return response()->json(['data' => $response->json()], 202);
    }

    /**
     * 자료 문서 키(AIB-11) — 이 봇의 지식 문서만. runtime 에는 키 · 제목만 넘긴다.
     *
     * @return list<array{docKey: string, title: string}>
     */
    private function materials(Bot $bot, object $body): array
    {
        $keys = $body->materials ?? [];
        if (! is_array($keys) || count($keys) > self::MATERIALS_MAX) {
            $this->failWith('materials', ['자료는 '.self::MATERIALS_MAX.'개까지의 문서 키 목록으로 보내 주세요.']);
        }
        $out = [];
        foreach ($keys as $key) {
            $doc = is_string($key) ? KnowledgeDoc::query()->where('bot_id', $bot->id)->where('doc_key', $key)->first() : null;
            if ($doc === null) {
                $this->failWith('materials', ['이 봇에 없는 자료 문서입니다: '.(is_string($key) ? $key : '?')]);
            }
            $out[] = ['docKey' => (string) $doc->doc_key, 'title' => (string) $doc->title];
        }

        return $out;
    }

    /** @return array{url: string, token: string} */
    private function agentLink(string $plain): array
    {
        return ['url' => rtrim((string) config('services.ai_agent.url'), '/'), 'token' => $plain];
    }

    /** @return Builder<AiAgentToken> */
    private function tokens(Bot $bot, string $runId)
    {
        return AiAgentToken::query()->where('bot_id', $bot->id)->where('run_id', $runId);
    }

    /** @return array<string, mixed>|null */
    private function limitsOf(string $runId): ?array
    {
        try {
            $response = $this->runtime->request()->get($this->runtime->url()."/internal/ai-builder/runs/{$runId}");
        } catch (ConnectionException) {
            return null;
        }
        $limits = $response->successful() ? $response->json('limits') : null;

        return is_array($limits) ? $limits : null;
    }

    /** @return array<string, mixed>|JsonResponse */
    private function readRun(Bot $bot, string $runId, int $after): array|JsonResponse
    {
        if (! preg_match(self::RUN_ID, $runId)) {
            return $this->missing();
        }
        if (! $this->runtime->configured()) {
            return $this->notConfigured();
        }
        try {
            $response = $this->runtime->request()->get($this->runtime->url()."/internal/ai-builder/runs/{$runId}", $after > 0 ? ['after' => $after] : []);
        } catch (ConnectionException) {
            return $this->unreachable();
        }
        if (! $response->successful()) {
            return $this->runtimeFailed($response);
        }
        $run = (array) $response->json();
        if (($run['botId'] ?? null) !== $bot->id) {
            return $this->missing();
        }

        return $run;
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => '없는 실행 기록입니다.'], 404);
    }

    private function notConfigured(): JsonResponse
    {
        return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 AI 봇 만들기를 쓸 수 없습니다.'], 503);
    }

    private function unreachable(): JsonResponse
    {
        return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.'], 503);
    }

    private function runtimeFailed(Response $response): JsonResponse
    {
        $status = $response->serverError() ? 502 : $response->status();

        return response()->json(['message' => (string) $response->json('message', "대화 실행 서비스가 받지 않았습니다({$response->status()}).")], $status);
    }
}
