<?php

namespace App\Support;

use App\Models\Bot;
use Illuminate\Http\Client\ConnectionException;

/**
 * 평가 세트 실행 — 문장마다 대화 실행 서비스의 나누기 결과를 받아 기대와 견준다.
 * 관리자 화면의 [평가 실행](admin src/lib/preview.ts 의 expectOk)과 같은 계산을 서버에서 한다 — AI 봇 만들기의 run_evals 도 이것을 쓴다.
 */
final class EvalRunner
{
    /** 대화 실행 서비스가 한 번에 받는 문장 수 */
    private const CHUNK = 100;

    public function __construct(private readonly RuntimeClient $runtime) {}

    /** 기대(인텐트 이름 · 문서 · 상담사 · 근거 없음)와 나누기 결과가 맞는지 */
    public static function expectOk(array $result, string $expect): bool
    {
        $kind = $result['kind'] ?? '';

        return match ($expect) {
            '문서' => $kind === 'doc',
            '상담사' => $kind === 'handoff',
            '근거 없음' => $kind === 'none',
            default => $kind === 'intent' && ($result['intent'] ?? null) === $expect,
        };
    }

    /**
     * @param  bool  $draftIntents  학습하지 않은 예시까지 쓸지(AI 봇 만들기)
     * @return array{total: int, correct: int, rate: ?int, wrong: list<array{q: string, expect: string, got: string}>}
     *
     * @throws EvalFailed 대화 실행 서비스에 닿지 않거나 거절했을 때
     */
    public function run(Bot $bot, bool $draftIntents = false): array
    {
        $evals = array_values(array_filter($bot->evals ?? [], fn (mixed $row): bool => is_array($row) && is_string($row[0] ?? null) && trim($row[0]) !== '' && is_string($row[1] ?? null)));
        if ($evals === []) {
            return ['total' => 0, 'correct' => 0, 'rate' => null, 'wrong' => []];
        }
        if (! $this->runtime->configured()) {
            throw new EvalFailed('대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않아 평가를 돌릴 수 없습니다.');
        }
        $snapshot = ReleaseSnapshot::preview($bot, null, $draftIntents);
        $results = [];
        foreach (array_chunk($evals, self::CHUNK) as $part) {
            try {
                $response = $this->runtime->postJson('/internal/preview/classify', ['snapshot' => $snapshot, 'texts' => array_map(fn (array $row): string => trim($row[0]), $part)], 30);
            } catch (ConnectionException) {
                throw new EvalFailed('대화 실행 서비스가 응답하지 않습니다.');
            }
            if (! $response->successful()) {
                throw new EvalFailed((string) $response->json('message', "대화 실행 서비스가 받지 않았습니다({$response->status()})."));
            }
            $results = [...$results, ...array_values((array) $response->json('results', []))];
        }
        $wrong = [];
        foreach ($evals as $i => [$q, $expect]) {
            $result = is_array($results[$i] ?? null) ? $results[$i] : [];
            if (! self::expectOk($result, $expect)) {
                $wrong[] = ['q' => $q, 'expect' => $expect, 'got' => (string) ($result['label'] ?? '결과 없음')];
            }
        }
        $total = count($evals);
        $correct = $total - count($wrong);

        return ['total' => $total, 'correct' => $correct, 'rate' => (int) round($correct / $total * 100), 'wrong' => $wrong];
    }
}
