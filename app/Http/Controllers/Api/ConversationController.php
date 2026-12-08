<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\RuntimeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 대화 기록 — 고객과 실제로 나눈 대화를 관리자 화면에 보여 준다.
 * 대화는 대화 실행 서비스가 갖고 있다(설계 서비스의 DB 에는 없다). 관리자 화면은 내부 비밀을 모르므로 설계 서비스가 비밀을 붙여 읽어 온다.
 * 읽기 전용 데모에서는 보여 주지 않는다 — 로그인 없이 열어 두는 곳이라, 다른 방문자가 나눈 대화가 그대로 보이게 된다.
 */
class ConversationController extends Controller
{
    public const HIDDEN_IN_DEMO = '읽기 전용 데모에서는 대화 기록을 보여 주지 않습니다. 다른 방문자가 나눈 대화가 들어 있기 때문입니다.';

    private const SESSION_PATTERN = '/^[0-9a-f]{32}$/';

    private const MAX_LIMIT = 100;

    private const MAX_DAYS = 90;

    public function __construct(private readonly RuntimeClient $runtime) {}

    /** 이 봇의 최근 대화 목록(고객이 한 번이라도 입력한 것). */
    public function index(Request $request, Bot $bot): JsonResponse
    {
        $limit = min(self::MAX_LIMIT, max(1, $request->integer('limit', 30)));

        return $this->read("/internal/bots/{$bot->id}/sessions", ['limit' => $limit]);
    }

    /** 최근 며칠의 대화를 결과별로 센 것과, 못 알아들은 말(대시보드 · 대화 기록 화면). */
    public function stats(Request $request, Bot $bot): JsonResponse
    {
        $days = min(self::MAX_DAYS, max(1, $request->integer('days', 7)));

        return $this->read("/internal/bots/{$bot->id}/sessions/stats", ['days' => $days]);
    }

    /**
     * 봇 운영 통계(4-ST) — 기간(한국 시간 날짜 from · to, 1~90일) 안에 시작한 대화의 결과 · 날짜별 · 시나리오별 수.
     * 기간 검사는 실행 서비스가 한다(어기면 422 와 까닭을 그대로 넘긴다). 고객 말 · 대화 id 는 응답에 없다.
     */
    public function botStats(Request $request, Bot $bot): JsonResponse
    {
        $query = array_map(fn ($v): string => is_string($v) ? mb_substr($v, 0, 10) : '', [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]);

        return $this->read("/internal/bots/{$bot->id}/stats", $query);
    }

    /** 대화 하나의 메시지와 실행 기록. 다른 봇의 대화는 보여 주지 않는다. */
    public function show(Bot $bot, string $sessionId): JsonResponse
    {
        if (! preg_match(self::SESSION_PATTERN, $sessionId)) {
            return response()->json(['message' => '대화를 찾을 수 없어요.'], 404);
        }

        return $this->read("/internal/sessions/{$sessionId}", [], fn (Response $response): bool => $response->json('botId') === $bot->id);
    }

    /**
     * 실행 서비스에서 읽어 그대로 돌려준다. 닿지 않거나 거절하면 사람이 읽을 문장을 돌려준다.
     *
     * @param  array<string, int|string>  $query
     * @param  (callable(Response): bool)|null  $belongs  받은 것이 이 봇의 것인지 본다
     */
    private function read(string $path, array $query = [], ?callable $belongs = null): JsonResponse
    {
        if (config('demo.read_only')) {
            return response()->json(['message' => self::HIDDEN_IN_DEMO], 403);
        }
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 대화 기록을 읽을 수 없습니다.'], 503);
        }
        try {
            $response = $this->runtime->request()->get($this->runtime->url().$path, $query);
        } catch (ConnectionException $exception) {
            Log::warning('대화 기록을 대화 실행 서비스에서 읽지 못했습니다.', ['path' => $path, 'error' => $exception->getMessage()]);

            return response()->json(['message' => '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인해 주세요.'], 503);
        }

        if ($response->status() === 401) {
            return response()->json(['message' => '설계 서비스와 대화 실행 서비스의 내부 비밀(INTERNAL_SECRET)이 맞지 않습니다.'], 502);
        }
        if (! $response->successful()) {
            $status = $response->serverError() ? 502 : $response->status();

            return response()->json(['message' => (string) $response->json('message', "대화 실행 서비스가 받지 않았습니다({$response->status()}).")], $status);
        }
        if ($belongs !== null && ! $belongs($response)) {
            return response()->json(['message' => '대화를 찾을 수 없어요.'], 404);
        }

        return response()->json(['data' => $response->json()]);
    }
}
