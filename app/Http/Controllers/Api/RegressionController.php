<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Models\RegressionTest;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 대화 단위 회귀 시험 — 봇 테스트에서 저장한 대화. 서버는 모양 · 상한만 보고 그대로 둔다.
 * 다시 돌려 견주는 일은 관리자 화면이 미리보기 대화로 한다(초안으로 돈다).
 */
class RegressionController extends Controller
{
    use ReadsJsonBody;

    public const LIMITS = ['tests' => 100, 'steps' => 50, 'say' => 30, 'nodes' => 200, 'text' => 2000, 'input' => 100, 'bytes' => 64 * 1024];

    public function index(Bot $bot): JsonResponse
    {
        return response()->json(['data' => RegressionTest::where('bot_id', $bot->id)->orderBy('id')->get()->map(fn (RegressionTest $t): array => $this->show($t))->all()]);
    }

    public function store(Request $request, Bot $bot): JsonResponse
    {
        if (RegressionTest::where('bot_id', $bot->id)->count() >= self::LIMITS['tests']) {
            $this->failWith('name', ['저장한 시험이 '.self::LIMITS['tests'].'개라 더 저장할 수 없습니다. 안 쓰는 시험을 지워 주세요.']);
        }
        $body = $this->jsonBody($request);
        $test = RegressionTest::create(['bot_id' => $bot->id, 'name' => $this->validName($body), 'body' => $this->validBody($body)]);

        return response()->json(['data' => $this->show($test)], 201);
    }

    /** 이름이나 내용(기대값을 지금 결과로 바꿀 때)을 바꾼다 */
    public function update(Request $request, Bot $bot, int $id): JsonResponse
    {
        $test = $this->find($bot, $id);
        $body = $this->jsonBody($request);
        if (property_exists($body, 'name')) {
            $test->name = $this->validName($body);
        }
        if (property_exists($body, 'steps') || property_exists($body, 'start')) {
            $test->body = $this->validBody($body);
        }
        $test->save();

        return response()->json(['data' => $this->show($test)]);
    }

    public function destroy(Bot $bot, int $id): JsonResponse
    {
        $this->find($bot, $id)->delete();

        return response()->json(['data' => ['deleted' => $id]]);
    }

    /** @return array{id: int, name: string, start: mixed, steps: mixed, updated: string} */
    private function show(RegressionTest $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'start' => $t->body->start ?? new \stdClass, 'steps' => $t->body->steps ?? [], 'updated' => DisplayTime::short($t->updated_at)];
    }

    private function find(Bot $bot, int $id): RegressionTest
    {
        return RegressionTest::where('bot_id', $bot->id)->whereKey($id)->firstOrFail();
    }

    private function validName(object $body): string
    {
        $name = trim($this->textField($body, 'name'));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->failWith('name', ['시험 이름은 1~80자로 넣어 주세요.']);
        }

        return $name;
    }

    /** 검사는 연관 배열로 하고, 저장은 받은 모양 그대로(빈 묶음 {} 가 [] 로 바뀌면 다시 돌릴 때 미리보기가 받지 않는다) */
    private function validBody(object $body): \stdClass
    {
        $L = self::LIMITS;
        $data = json_decode(json_encode(['start' => $body->start ?? new \stdClass, 'steps' => $body->steps ?? null]), true);
        if (strlen((string) json_encode($data)) > $L['bytes']) {
            $this->failWith('steps', ['시험 하나는 '.($L['bytes'] / 1024).'KB 까지입니다. 대화를 나눠 저장해 주세요.']);
        }
        $start = is_array($data['start']) ? $data['start'] : [];
        foreach (['caller', 'customerId', 'startCode'] as $key) {
            if (isset($start[$key]) && (! is_string($start[$key]) || mb_strlen($start[$key]) > $L['input'])) {
                $this->failWith('start', ["{$key} 는 {$L['input']}자까지의 글이어야 합니다."]);
            }
        }
        if (isset($start['vars']) && (! is_array($start['vars']) || array_is_list($start['vars']) && $start['vars'] !== [])) {
            $this->failWith('start', ['시작 변수는 이름과 값의 묶음이어야 합니다.']);
        }
        $steps = $data['steps'];
        if (! is_array($steps) || ! array_is_list($steps) || $steps === [] || count($steps) > $L['steps']) {
            $this->failWith('steps', ["턴은 1~{$L['steps']}개여야 합니다."]);
        }
        foreach ($steps as $i => $step) {
            $n = $i + 1;
            if (! is_array($step) || ! array_key_exists('input', $step) || ! is_array($step['expect'] ?? null)) {
                $this->failWith('steps', ["{$n}번째 턴의 모양이 맞지 않습니다(input · expect)."]);
            }
            if ($step['input'] !== null && (! is_array($step['input']) || ! is_string($step['input']['type'] ?? null))) {
                $this->failWith('steps', ["{$n}번째 턴의 입력에 종류(type)가 없습니다."]);
            }
            if ($i > 0 && $step['input'] === null) {
                $this->failWith('steps', ["{$n}번째 턴에 입력이 없습니다. 입력 없는 턴은 대화를 여는 첫 턴뿐입니다."]);
            }
            foreach (['say' => $L['say'], 'nodes' => $L['nodes']] as $key => $max) {
                $list = $step['expect'][$key] ?? null;
                if (! is_array($list) || ! array_is_list($list) || count($list) > $max || array_filter($list, fn ($v) => ! is_string($v) || mb_strlen($v) > $L['text']) !== []) {
                    $this->failWith('steps', ["{$n}번째 턴의 기대값 {$key} 는 글 목록({$max}개까지)이어야 합니다."]);
                }
            }
        }

        $start = is_object($body->start ?? null) ? $body->start : new \stdClass;
        if (isset($start->vars) && $start->vars === []) {
            $start->vars = new \stdClass;
        }

        return (object) ['start' => $start, 'steps' => $body->steps];
    }
}
