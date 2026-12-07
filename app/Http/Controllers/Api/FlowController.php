<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\FlowResource;
use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use App\Support\BotNlu;
use App\Support\DisplayTime;
use App\Support\GraphValidator;
use App\Support\ReleasePublisher;
use App\Support\SaveRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FlowController extends Controller
{
    use ReadsJsonBody;

    private const KEY_PATTERN = '/^[A-Za-z0-9_]{1,40}$/';

    public function store(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        $key = $this->textField($body, 'id');
        if (! preg_match(self::KEY_PATTERN, $key)) {
            $this->failWith('id', ['시나리오 키는 영문·숫자·밑줄 1~40자입니다.']);
        }
        if ($bot->flows()->where('flow_key', $key)->exists()) {
            $this->failWith('id', ['이미 있는 시나리오 키입니다.']);
        }
        $name = $this->validName($this->textField($body, 'name'));
        $errors = GraphValidator::saveErrors($body->graph ?? null, BotNlu::normalizeEntities($bot->getAttribute('entities') ?? []));
        if ($errors !== []) {
            $this->failWith('graph', $errors);
        }

        $flow = Flow::create([
            'bot_id' => $bot->id,
            'flow_key' => $key,
            'name' => $name,
            'customer_name' => $this->customerName($body),
            'kind' => in_array($body->kind ?? '', Flow::KINDS, true) ? $body->kind : Flow::SCENARIO,
            'active' => (bool) ($body->active ?? true) && ! ($body->archived ?? false),
            'archived' => (bool) ($body->archived ?? false),
            'graph' => $body->graph,
            'position' => (int) $bot->flows()->max('position') + 1,
        ]);

        return (new FlowResource($flow))->response()->setStatusCode(201);
    }

    /** [저장] — 초안 그래프와 이름·사용 여부·보관을 바꾼다. 운영 버전(live)은 그대로다. */
    public function update(Request $request, Bot $bot, string $flowKey, ReleasePublisher $releases): FlowResource
    {
        $flow = $this->findFlow($bot, $flowKey);
        $body = $this->jsonBody($request);
        SaveRevision::guard($body, FlowResource::revOf($flow));
        if (property_exists($body, 'name')) {
            $flow->name = $this->validName($this->textField($body, 'name'));
        }
        if (property_exists($body, 'customerName')) {
            $flow->customer_name = $this->customerName($body);
        }
        if (property_exists($body, 'archived')) {
            $this->archive($bot, $flow, (bool) $body->archived);
        }
        if (property_exists($body, 'active')) {
            if ((bool) $body->active && $flow->archived) {
                $this->failWith('active', ['보관한 시나리오는 켤 수 없습니다. 보관을 먼저 풀어 주세요.']);
            }
            if ((bool) $body->active && ! $flow->active) {
                $this->guardTurningOn($bot, $flow);
            }
            $flow->active = (bool) $body->active;
        }
        if (property_exists($body, 'graph')) {
            $errors = GraphValidator::saveErrors($body->graph, BotNlu::normalizeEntities($bot->getAttribute('entities') ?? []));
            if ($errors !== []) {
                $this->failWith('graph', $errors);
            }
            $flow->graph = $body->graph;
        }
        $flow->save();
        // 초안만 바뀌면 릴리스는 생기지 않는다. 공개된 흐름의 이름이나 사용 여부가 바뀌면 생긴다
        $releases->sync($bot, 'flow_saved');

        return new FlowResource($flow);
    }

    public function destroy(Bot $bot, string $flowKey, ReleasePublisher $releases): JsonResponse
    {
        $flow = $this->findFlow($bot, $flowKey);
        if (in_array($flow->kind, Flow::SYSTEM_KINDS, true)) {
            $this->failWith('kind', ['기본 흐름은 지울 수 없습니다.']);
        }
        $callers = $this->moduleCallers($bot, $flow);
        if ($callers !== []) {
            $this->failWith('kind', ['이 모듈을 부르는 시나리오가 있어 지울 수 없습니다: '.implode(', ', $callers)]);
        }
        $flow->delete();
        $releases->sync($bot, 'flow_deleted');

        return response()->json(['data' => ['deleted' => $flowKey]]);
    }

    /** [공개] — 보낸 그래프가 있으면 먼저 저장하고, 서버 검사를 통과하면 새 운영 버전을 만든다(덮어쓰지 않고 번호를 올린다). */
    public function publish(Request $request, Bot $bot, string $flowKey, ReleasePublisher $releases): JsonResponse
    {
        $flow = $this->findFlow($bot, $flowKey);
        $body = $this->jsonBody($request);
        $graph = property_exists($body, 'graph') ? $body->graph : $flow->graph;
        $intentNames = array_column(BotNlu::fromStored($bot->intents ?? []), 'name');
        $publishedDocs = $bot->knowledgeDocs()->published()->pluck('doc_key')->all();
        $errors = GraphValidator::publishErrors((object) $graph, $flow->flow_key, $flow->kind, $this->flowsOf($bot), $intentNames, $publishedDocs, GraphValidator::botToolInputs($bot->settings), BotNlu::normalizeEntities($bot->getAttribute('entities') ?? []));
        if ($errors !== []) {
            $this->failWith('graph', $errors);
        }
        $memo = mb_substr(trim($this->textField($body, 'memo')), 0, 200);

        $publish = DB::transaction(function () use ($bot, $flow, $graph, $memo) {
            $version = ($flow->live_version ?? 0) + 1;
            $flow->graph = $graph;
            $flow->live_graph = $graph;
            $flow->live_version = $version;
            $flow->live_name = $flow->name;
            $flow->live_customer_name = $flow->customer_name;
            $flow->live_at = now();
            $flow->save();

            return FlowPublish::create([
                'bot_id' => $bot->id,
                'flow_key' => $flow->flow_key,
                'flow_name' => $flow->name,
                'customer_name' => $flow->customer_name,
                'version' => $version,
                'memo' => $memo,
                // 이 판의 그래프를 남긴다 — 이전 판과 견주고 초안으로 되돌릴 때 쓴다
                'graph' => $graph,
                'published_at' => now(),
            ]);
        });
        $releases->sync($bot, 'flow_published');

        return response()->json(['data' => [
            'flow' => (new FlowResource($flow->fresh()))->resolve(),
            'publish' => ['flow' => $publish->flow_name, 'ver' => $publish->version, 'at' => DisplayTime::short($publish->published_at), 'memo' => $publish->memo],
        ]]);
    }

    /**
     * 보관 · 보관 풀기. 보관하면 끄고, 풀어도 꺼진 채로 둔다(켜는 것은 따로 — 같은 인텐트 검사를 거치게).
     * 기본 흐름과 부르는 곳이 있는 모듈은 지울 때처럼 보관하지 못한다.
     */
    private function archive(Bot $bot, Flow $flow, bool $archived): void
    {
        if ($archived && ! $flow->archived) {
            if (in_array($flow->kind, Flow::SYSTEM_KINDS, true)) {
                $this->failWith('archived', ['기본 흐름은 보관할 수 없습니다.']);
            }
            $callers = $this->moduleCallers($bot, $flow);
            if ($callers !== []) {
                $this->failWith('archived', ['이 모듈을 부르는 시나리오가 있어 보관할 수 없습니다: '.implode(', ', $callers)]);
            }
            $flow->active = false;
        }
        $flow->archived = $archived;
    }

    /**
     * 이 모듈을 부르는 다른 흐름의 이름(초안 · 운영 버전 어느 쪽이든). 모듈이 아니면 빈 목록.
     *
     * @return list<string>
     */
    private function moduleCallers(Bot $bot, Flow $flow): array
    {
        if ($flow->kind !== Flow::MODULE) {
            return [];
        }

        return $bot->flows
            ->filter(fn (Flow $other): bool => $other->isNot($flow) && in_array($flow->flow_key, [...GraphValidator::moduleCalls($other->graph), ...GraphValidator::moduleCalls($other->live_graph)], true))
            ->pluck('name')->values()->all();
    }

    private function findFlow(Bot $bot, string $flowKey): Flow
    {
        return $bot->flows()->where('flow_key', $flowKey)->firstOrFail();
    }

    /**
     * 공개 검사가 보는 같은 봇의 흐름들.
     *
     * @return list<array{key: string, name: string, kind: string, active: bool, live: ?object}>
     */
    private function flowsOf(Bot $bot): array
    {
        return $bot->flows->map(fn (Flow $item): array => ['key' => $item->flow_key, 'name' => $item->name, 'kind' => $item->kind, 'active' => (bool) $item->active, 'live' => $item->live_graph])->values()->all();
    }

    /** 꺼 둔 시나리오를 켤 때 — 같은 인텐트로 시작하는 공개된 시나리오가 이미 켜져 있으면 막는다(둘 중 하나만 고객에게 나가므로). */
    private function guardTurningOn(Bot $bot, Flow $flow): void
    {
        if ($flow->kind !== Flow::SCENARIO || $flow->live_graph === null) {
            return;
        }
        $intent = GraphValidator::startIntent($flow->live_graph);
        $other = $intent === '' ? null : GraphValidator::liveScenarioStartingWith($intent, $flow->flow_key, $this->flowsOf($bot));
        if ($other !== null) {
            $this->failWith('active', ["「{$intent}」 인텐트로 시작하는 시나리오가 이미 공개되어 켜져 있습니다(「{$other}」). 그 시나리오를 먼저 끄세요."]);
        }
    }

    /** 고객용 이름 — 앞뒤 빈칸을 지우고 40자까지. 비우면 null(시나리오 이름을 쓴다) */
    private function customerName(object $body): ?string
    {
        $value = $body->customerName ?? null;
        if ($value !== null && ! is_string($value)) {
            $this->failWith('customerName', ['고객용 이름은 글자로 넣어 주세요.']);
        }
        $value = trim((string) $value);
        if (mb_strlen($value) > 40) {
            $this->failWith('customerName', ['고객용 이름은 40자까지 넣을 수 있습니다.']);
        }

        return $value === '' ? null : $value;
    }

    private function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            $this->failWith('name', ['시나리오 이름은 1~80자로 넣어 주세요.']);
        }

        return $name;
    }
}
