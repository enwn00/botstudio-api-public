<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Models\Flow;
use App\Support\FormRules;
use App\Support\GraphValidator;
use App\Support\ReleaseSnapshot;
use App\Support\RuntimeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * 미리보기 — 관리자 테스트 탭이 공개 전 초안을 대화 실행 서비스의 엔진으로 돌려 본다(설계_MSA_전환.md R4).
 * 관리자 화면은 내부 비밀을 모르므로 설계 서비스가 초안 스냅샷을 만들고 비밀을 붙여 넘긴다.
 * 고객에게 나가는 릴리스는 건드리지 않는다.
 */
class PreviewController extends Controller
{
    use ReadsJsonBody;

    private const KEY_PATTERN = '/^[A-Za-z0-9_]{1,40}$/';

    private const SESSION_PATTERN = '/^p[0-9a-f]{32}$/';

    /**
     * 엔진이 일하는 요청이라 릴리스 전달보다 넉넉히 기다린다(문서 답을 언어 모델이 만들 때를 생각한 값).
     * 실행 서비스의 한 턴 모델 대기 예산(LLM_TURN_BUDGET_MS, 기본 25초)보다 길어야 한다 — 실행 서비스 README 「시간 제한의 순서」.
     */
    private const TIMEOUT_SECONDS = 30;

    public function __construct(private readonly RuntimeClient $runtime) {}

    /**
     * 테스트 대화 시작 — 보낸 초안 흐름(없으면 저장된 초안)으로 스냅샷을 만든다. from 은 시작할 흐름(없으면 시작 인사).
     * 봇 테스트(흐름 지도 · 편집기 위쪽 막대)는 시작 변수(vars)와 테스트 입력값(caller · customerId · startCode)을 더 보낸다 —
     * 모양 검사(sys_ 이름 막기 포함)는 대화 실행 서비스가 한다. 새로고침은 이것을 다시 불러 새 대화를 연다.
     */
    public function start(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $snapshot = ReleaseSnapshot::preview($bot, $this->draftFlows($body), $request->attributes->has('ai_agent'));
        $from = is_string($body->from ?? null) && $body->from !== '' ? $body->from : null;
        $test = [];
        foreach (['vars', 'caller', 'customerId', 'startCode'] as $key) {
            if (property_exists($body, $key)) {
                $test[$key] = $body->{$key};
            }
        }

        return $this->forward('/internal/preview/sessions', [
            'snapshot' => $snapshot,
            'from' => $from,
            'toolResults' => $body->toolResults ?? new \stdClass,
            ...$test,
            ...$this->fetchFlag(),
        ], adminOnly: true);
    }

    /** 봇 테스트 창을 닫았을 때 — 대화 실행 서비스에 대화 끊기를 알린다(이미 지워졌어도 204). */
    public function close(Bot $bot, string $sessionId): JsonResponse
    {
        if (! preg_match(self::SESSION_PATTERN, $sessionId)) {
            return response()->json(null, 204);
        }
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 테스트할 수 없습니다.'], 503);
        }
        try {
            $response = $this->runtime->request()->delete($this->runtime->url()."/internal/preview/sessions/{$sessionId}");
        } catch (ConnectionException) {
            return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.'], 503);
        }

        return $response->successful() ? response()->json(null, 204) : response()->json(['message' => "대화 실행 서비스가 받지 않았습니다({$response->status()})."], 502);
    }

    /** 테스트 대화에 입력 하나. 시험 상황(toolResults)을 바꿨으면 함께 보낸다. */
    public function input(Request $request, Bot $bot, string $sessionId): JsonResponse
    {
        if (! preg_match(self::SESSION_PATTERN, $sessionId)) {
            return response()->json(['message' => '미리보기 대화를 찾을 수 없어요. 처음부터 다시 시작해 주세요.'], 404);
        }
        $body = $this->jsonBody($request);
        $payload = ['input' => $body->input ?? null];
        if (property_exists($body, 'toolResults')) {
            $payload['toolResults'] = $body->toolResults;
        }

        return $this->forward("/internal/preview/sessions/{$sessionId}/input", $payload, adminOnly: true);
    }

    /** 문장들을 어디로 보낼지 — 의도 테스트, 평가 세트, 빠른 메뉴 확인이 쓴다. */
    public function classify(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);

        return $this->forward('/internal/preview/classify', [
            'snapshot' => ReleaseSnapshot::preview($bot, $this->draftFlows($body), $request->attributes->has('ai_agent')),
            'texts' => $body->texts ?? null,
        ]);
    }

    /**
     * 노드 하나의 미리보기 — 목록 · 웹 콘텐츠 · 입력 폼 · 차트 설정 창이 저장하기 전의 설정과 시험 값으로 고객에게 보일 메시지를 본다.
     * 읽기 전용 데모에서는 미들웨어가 막는다(방문자가 고른 주소를 서버가 가져오지 않게).
     */
    public function node(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $node = $body->node ?? null;
        if (! is_object($node) || ! in_array($node->type ?? null, ['list', 'web', 'form', 'chart'], true) || ! is_object($node->cfg ?? null)) {
            $this->failWith('node', ['node 는 목록 · 웹 콘텐츠 · 입력 폼 · 차트 노드({ type, cfg })여야 합니다.']);
        }

        return $this->forward('/internal/preview/node', [
            'snapshot' => ReleaseSnapshot::preview($bot, $this->draftFlows($body)),
            'node' => $node,
            'vars' => is_object($body->vars ?? null) ? $body->vars : new \stdClass,
            ...$this->fetchFlag(),
        ]);
    }

    /** 등록 도구 시험 호출 — 목록 설정 창이 도구가 실제로 돌려주는 항목으로 미리 본다. 도구 정의는 저장된 봇 설정에서만 읽는다. */
    public function tool(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        if (! is_string($body->tool ?? null) || $body->tool === '') {
            $this->failWith('tool', ['시험 호출할 도구를 고르세요.']);
        }

        return $this->forward('/internal/preview/tool', [
            'snapshot' => ReleaseSnapshot::preview($bot),
            'tool' => $body->tool,
            'inputs' => is_object($body->inputs ?? null) ? $body->inputs : new \stdClass,
        ]);
    }

    /**
     * API 선택지 시험 호출 — 입력 폼 설정 창의 [시험 호출]. 저장하기 전의 항목 설정(field)과 도구 입력마다의 시험 값으로 꺼낸 보기(앞 10개) · 개수 · 상태를 본다.
     * 도구 정의는 저장된 봇 설정에서만 읽는다. 읽기 전용 데모에서는 「바깥 가져오기 끔」을 붙여 예시 API 도구(흉내 응답)만 부른다.
     */
    public function options(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $field = $body->field ?? null;
        if (! is_object($field) || ! is_object($field->source ?? null) || ! is_string($field->source->tool ?? null) || $field->source->tool === '') {
            $this->failWith('field', ['보기를 API 로 불러오는 항목 설정(field.source 의 도구)을 보내 주세요.']);
        }

        return $this->forward('/internal/preview/options', [
            'snapshot' => ReleaseSnapshot::preview($bot),
            'field' => $field,
            'inputs' => is_object($body->inputs ?? null) ? $body->inputs : new \stdClass,
            ...$this->fetchFlag(),
        ]);
    }

    /**
     * 주소 찾기 시험 호출 — 입력 폼 설정 창의 주소 찾기 [시험 호출]. 저장하기 전의 주소 항목 설정(field)과 검색어로 찾은 주소(앞 20개) · 개수 · 상태를 본다.
     * 도구 정의는 저장된 봇 설정에서만 읽는다. 읽기 전용 데모에서는 「바깥 가져오기 끔」을 붙여 예시 API 도구(흉내 응답)만 부른다.
     */
    public function address(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $field = $body->field ?? null;
        if (! is_object($field) || ! is_object($field->search ?? null) || ! is_string($field->search->tool ?? null) || $field->search->tool === '') {
            $this->failWith('field', ['주소 찾기 도구가 있는 주소 항목 설정(field.search 의 도구)을 보내 주세요.']);
        }
        $query = $this->textField($body, 'query');
        $length = mb_strlen(trim($query));
        if ($length < 2 || $length > FormRules::LIMITS['addressQuery']) {
            $this->failWith('query', ['검색어는 2~'.FormRules::LIMITS['addressQuery'].'자로 넣어 주세요.']);
        }

        return $this->forward('/internal/preview/address', [
            'snapshot' => ReleaseSnapshot::preview($bot),
            'field' => $field,
            'query' => trim($query),
            ...$this->fetchFlag(),
        ]);
    }

    /**
     * 읽기 전용 데모에서는 「바깥 가져오기 끔」을 붙인다 — 로그인하지 않은 방문자가 저장하지 않은 설정(웹 콘텐츠 주소 · 이미지 주소)을 보내도
     * 대화 실행 서비스가 그 주소를 가져오지 않는다.
     *
     * @return array{fetch?: false}
     */
    private function fetchFlag(): array
    {
        return config('demo.read_only') ? ['fetch' => false] : [];
    }

    /** 검색 시험 — 지식 화면에서 질문 하나로 찾은 조각 · 점수와 만든 답을 본다(초안 문서 포함). */
    public function knowledge(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $payload = ['snapshot' => ReleaseSnapshot::preview($bot), 'query' => $body->query ?? null];
        if (is_numeric($body->minScore ?? null)) {
            $payload['minScore'] = (float) $body->minScore;
        }

        return $this->forward('/internal/preview/knowledge', $payload);
    }

    /**
     * 관리자 화면이 들고 있는 초안 흐름(저장 전 편집 포함). 보내지 않았으면 null — 저장된 초안을 쓴다.
     *
     * @return list<array<string, mixed>>|null
     */
    private function draftFlows(object $body): ?array
    {
        if (! property_exists($body, 'flows')) {
            return null;
        }
        if (! is_array($body->flows)) {
            $this->failWith('flows', ['flows 는 흐름 배열이어야 합니다.']);
        }
        $flows = [];
        $errors = [];
        foreach ($body->flows as $index => $flow) {
            if (! is_object($flow) || ! is_string($flow->id ?? null) || ! preg_match(self::KEY_PATTERN, $flow->id)
                || ! is_string($flow->name ?? null) || ! in_array($flow->kind ?? null, Flow::KINDS, true)) {
                $errors[] = ($index + 1).'번째 흐름의 모양이 맞지 않습니다(id · name · kind).';

                continue;
            }
            foreach (GraphValidator::structureErrors($flow->graph ?? null) as $error) {
                $errors[] = "「{$flow->name}」: {$error}";
            }
            // 고객용 이름 — 보낸 칸이 있으면 그 값(비우면 시나리오 이름), 없으면 미리보기에서 저장된 값을 쓴다
            $customer = property_exists($flow, 'customerName') ? ['customerName' => is_string($flow->customerName) && trim($flow->customerName) !== '' ? mb_substr(trim($flow->customerName), 0, 40) : null] : [];
            $flows[] = ['id' => $flow->id, 'name' => $flow->name, ...$customer, 'kind' => $flow->kind, 'active' => (bool) ($flow->active ?? true), 'graph' => $flow->graph ?? null];
        }
        if ($errors !== []) {
            $this->failWith('flows', $errors);
        }

        return $flows;
    }

    /**
     * 실행 서비스에 넘기고 답을 그대로 돌려준다. 실행 서비스가 거절하면 그 문장을, 닿지 않으면 사람이 읽을 문장을 돌려준다.
     *
     * adminOnly 인 대화 응답은 로그인한 관리자가 아니면(읽기 전용 데모의 방문자) 실행 기록 · 변수 · 턴 분석을 지우고 넘긴다 — 대화와 지금 노드만 남는다.
     * AI 봇 만들기 토큰(그 봇의 초안을 만드는 실행)은 지우지 않는다 — 회귀 시험을 다시 돌릴 때 지나간 노드(turn.path)를 견준다.
     *
     * @param  array<string, mixed>  $payload
     */
    private function forward(string $path, array $payload, bool $adminOnly = false): JsonResponse
    {
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 테스트할 수 없습니다.'], 503);
        }
        try {
            $response = $this->runtime->postJson($path, $payload, self::TIMEOUT_SECONDS);
        } catch (ConnectionException $exception) {
            Log::warning('미리보기를 대화 실행 서비스에 넘기지 못했습니다.', ['path' => $path, 'error' => $exception->getMessage()]);

            return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.'], 503);
        }

        if ($response->status() === 401) {
            return response()->json(['message' => '설계 서비스와 대화 실행 서비스의 내부 비밀(INTERNAL_SECRET)이 맞지 않습니다.'], 502);
        }
        if (! $response->successful()) {
            $status = $response->serverError() ? 502 : $response->status();

            return response()->json([
                'message' => (string) $response->json('message', "대화 실행 서비스가 받지 않았습니다({$response->status()})."),
                'errors' => ['runtime' => array_values((array) $response->json('errors', []))],
            ], $status);
        }

        $data = $response->json();
        if ($adminOnly && ! Auth::check() && ! request()->attributes->has('ai_agent') && is_array($data)) {
            $data = self::withoutLogs($data);
        }

        return response()->json(['data' => $data], $response->status());
    }

    /**
     * 로그 · 변수를 뺀 대화 응답 — 화면이 같은 모양으로 읽도록 debug 는 빈 값으로 두고 지금 노드(at)만 남긴다.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function withoutLogs(array $data): array
    {
        unset($data['turn'], $data['context']);
        if (isset($data['debug']) && is_array($data['debug'])) {
            $data['debug'] = ['trace' => [], 'vars' => new \stdClass, 'at' => $data['debug']['at'] ?? null, 'stack' => [], 'toolResults' => new \stdClass];
        }

        return $data;
    }
}
