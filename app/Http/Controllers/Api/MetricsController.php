<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\RuntimeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * 대화 턴 지표 — 대화 실행 서비스의 GET /internal/metrics(최근 창 window · 누적 total · 나누기별 byRoute · 단계별 byStage)를
 * 관리자에게 그대로 넘긴다(3-9). 관리자 화면은 내부 비밀을 모르므로 설계 서비스가 비밀을 붙여 읽어 온다.
 * 지표에는 고객이 한 말이 들어 있지 않지만, 운영 중인 서비스의 상태라 로그인 없이 여는 읽기 전용 데모에서는 보여 주지 않는다.
 */
class MetricsController extends Controller
{
    public const HIDDEN_IN_DEMO = '읽기 전용 데모에서는 운영 지표를 보여 주지 않습니다.';

    public const RUNTIME_DOWN = '대화 실행 서비스가 응답하지 않아 지표를 읽을 수 없습니다. 서비스가 떠 있는지 확인해 주세요.';

    public function __construct(private readonly RuntimeClient $runtime) {}

    public function __invoke(): JsonResponse
    {
        if (config('demo.read_only')) {
            return response()->json(['message' => self::HIDDEN_IN_DEMO], 403);
        }
        if (! $this->runtime->configured()) {
            return response()->json(['message' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 지표를 읽을 수 없습니다.'], 503);
        }
        try {
            $response = $this->runtime->request()->get($this->runtime->url().'/internal/metrics');
        } catch (ConnectionException $exception) {
            Log::warning('지표를 대화 실행 서비스에서 읽지 못했습니다.', ['error' => $exception->getMessage()]);

            return response()->json(['message' => self::RUNTIME_DOWN], 503);
        }

        if ($response->status() === 401) {
            return response()->json(['message' => '설계 서비스와 대화 실행 서비스의 내부 비밀(INTERNAL_SECRET)이 맞지 않습니다.'], 502);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            return response()->json(['message' => "대화 실행 서비스가 지표를 주지 않았습니다({$response->status()})."], 502);
        }

        return response()->json(['data' => $response->json()]);
    }
}
