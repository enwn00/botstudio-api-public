<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\FlowResource;
use App\Models\AiAgentToken;
use App\Models\Bot;
use App\Models\Flow;
use App\Models\KnowledgeDoc;
use App\Support\BotNlu;
use App\Support\EvalFailed;
use App\Support\EvalRunner;
use App\Support\KnowledgeImporter;
use App\Support\ReleasePublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * AI 봇 만들기의 도구 경로(AIB-C · AIB-26) — 대화 실행 서비스가 실행 하나에만 쓰는 토큰으로 부른다.
 * 모두 그 봇 하나의 초안만 건드린다. 공개 · 학습 · 삭제 · 설정 경로는 여기에 없고, 토큰으로 관리자 API 를 부르면 403 이다.
 * 저장 검사(엔터티 · 인텐트 · 그래프 · 문서)는 관리자 화면과 같은 컨트롤러를 거친다 — 막히면 그 문장이 그대로 도구 결과가 된다.
 *
 * 고객에게 바로 나가는 것은 건드리지 않는다:
 * - 엔터티는 저장하면 릴리스에 실리므로, 새 엔터티만 더한다(있는 엔터티는 관리자가 고친다).
 * - 인텐트는 새 인텐트를 더하거나 있는 인텐트에 예시를 더한다. 예시는 학습하기 전이라 고객에게 나가지 않는다(학습은 관리자가 한다).
 * - 시나리오 · 지식 문서는 새로 만들고, 고치는 것은 이 실행이 만든 것만 — 관리자가 하던 초안을 덮지 않는다.
 */
class AiAgentController extends Controller
{
    use ReadsJsonBody;

    /** read_bot — 지금 인텐트 · 엔터티 · 시나리오 · 지식 문서 · 평가 세트 */
    public function show(Request $request, Bot $bot): JsonResponse
    {
        $token = $this->token($request);
        $flows = [];
        foreach (Flow::query()->where('bot_id', $bot->id)->orderBy('position')->orderBy('id')->get() as $flow) {
            $flows[] = [
                'id' => $flow->flow_key, 'name' => $flow->name, 'kind' => $flow->kind, 'active' => (bool) $flow->active,
                'published' => $flow->live_version !== null, 'liveVersion' => $flow->live_version, 'madeByThisRun' => $token->made('flows', $flow->flow_key),
            ];
        }
        $docs = [];
        foreach (KnowledgeDoc::query()->where('bot_id', $bot->id)->orderBy('position')->orderBy('id')->get() as $doc) {
            $docs[] = ['id' => $doc->doc_key, 'title' => $doc->title, 'published' => $doc->live_version !== null, 'madeByThisRun' => $token->made('docs', $doc->doc_key)];
        }

        return response()->json(['data' => [
            'name' => $bot->name,
            'intents' => array_map(fn (array $intent): array => [
                'name' => $intent['name'],
                'desc' => $intent['desc'],
                'examples' => array_column($intent['examples'], 'text'),
                'trained' => count(array_filter($intent['examples'], fn (array $e): bool => $e['trained'])),
                'slots' => $intent['slots'],
                'answer' => $intent['answer'],
            ], BotNlu::fromStored($bot->intents ?? [])),
            'entities' => BotNlu::normalizeEntities($bot->entities ?? []),
            'flows' => $flows,
            'knowledge' => $docs,
            'evals' => $bot->evals ?? [],
        ]]);
    }

    /** save_entities — 새 엔터티만 더한다 */
    public function addEntities(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        if (! is_array($body->entities ?? null) || $body->entities === []) {
            $this->failWith('entities', ['entities 에 더할 엔터티를 1개 이상 넣어 주세요.']);
        }
        $current = BotNlu::normalizeEntities($bot->entities ?? []);
        $ids = array_column($current, 'id');
        $names = array_column($current, 'name');
        $adding = BotNlu::normalizeEntities($this->toArray($body->entities));
        $errors = [];
        foreach ($adding as $entity) {
            if (in_array($entity['id'], $ids, true) || in_array($entity['name'], $names, true)) {
                $errors[] = "이미 있는 엔터티 「{$entity['name']}」({$entity['id']})는 관리자가 고칩니다. 새 엔터티만 더할 수 있습니다.";
            }
        }
        if ($errors !== []) {
            $this->failWith('entities', $errors);
        }
        $this->patchBot($bot, ['entities' => [...$current, ...$adding]]);

        return $this->saved($bot, ['added' => array_column($adding, 'id')]);
    }

    /** save_intents — 새 인텐트를 더하거나 있는 인텐트에 예시를 더한다(학습하지 않는다) */
    public function addIntents(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        if (! is_array($body->intents ?? null) || $body->intents === []) {
            $this->failWith('intents', ['intents 에 더할 인텐트를 1개 이상 넣어 주세요.']);
        }
        $stored = BotNlu::fromStored($bot->intents ?? []);
        $byName = [];
        foreach ($stored as $i => $intent) {
            $byName[$intent['name']] = $i;
        }
        $next = array_map(fn (array $intent): array => [...$intent, 'examples' => array_column($intent['examples'], 'text')], $stored);
        $errors = [];
        $added = [];
        $extended = [];
        foreach ($this->toArray($body->intents) as $row) {
            $row = is_array($row) ? $row : [];
            $name = trim((string) ($row['name'] ?? ''));
            $examples = array_values(array_filter(array_map(fn (mixed $e): string => trim(is_string($e) ? $e : (string) (is_array($e) ? ($e['text'] ?? '') : '')), is_array($row['examples'] ?? null) ? $row['examples'] : []), fn (string $e): bool => $e !== ''));
            if (! array_key_exists($name, $byName)) {
                $next[] = ['name' => $name, 'desc' => (string) ($row['desc'] ?? ''), 'examples' => $examples, 'slots' => is_array($row['slots'] ?? null) ? $row['slots'] : [], 'answer' => (string) ($row['answer'] ?? '')];
                $byName[$name] = count($next) - 1;
                $added[] = $name;

                continue;
            }
            // 빈 칸(엄격 스키마라 늘 오는 칸)은 보내지 않은 것으로 본다
            $have = $stored[$byName[$name]] ?? null;
            if ($have !== null) {
                foreach (['desc', 'answer'] as $field) {
                    if (trim((string) ($row[$field] ?? '')) !== '' && trim((string) $row[$field]) !== $have[$field]) {
                        $errors[] = "있는 인텐트 「{$name}」의 {$field} 는 관리자가 고칩니다. 예시만 더할 수 있습니다.";
                    }
                }
                if (is_array($row['slots'] ?? null) && $row['slots'] !== [] && $row['slots'] !== $have['slots']) {
                    $errors[] = "있는 인텐트 「{$name}」의 slots 는 관리자가 고칩니다. 예시만 더할 수 있습니다.";
                }
            }
            $next[$byName[$name]]['examples'] = array_values(array_unique([...$next[$byName[$name]]['examples'], ...$examples]));
            $extended[] = $name;
        }
        if ($errors !== []) {
            $this->failWith('intents', $errors);
        }
        $this->patchBot($bot, ['intents' => $next]);

        return $this->saved($bot, ['added' => $added, 'extended' => array_values(array_unique($extended)), 'note' => '예시는 학습 전입니다. 테스트 대화 · 나누기 · 평가에는 쓰이고, 고객에게는 관리자가 학습해야 나갑니다.']);
    }

    /** save_flow(새로) — 시나리오를 초안으로 만든다 */
    public function storeFlow(Request $request, Bot $bot, FlowController $flows): JsonResponse
    {
        $response = $flows->store($request, $bot);
        $key = (string) ($response->getData(true)['data']['id'] ?? '');
        if ($key !== '') {
            $this->token($request)->remember('flows', $key);
        }

        return $response;
    }

    /** save_flow(고치기) — 이 실행이 만든 시나리오의 초안만 */
    public function updateFlow(Request $request, Bot $bot, string $flowKey, FlowController $flows, ReleasePublisher $releases): JsonResponse
    {
        $this->onlyMade($request, 'flows', $flowKey, '시나리오');
        $body = $this->jsonBody($request);
        if (property_exists($body, 'archived')) {
            $this->failWith('archived', ['보관은 관리자가 합니다.']);
        }

        return $flows->update($request, $bot, $flowKey, $releases)->response();
    }

    /** read_doc — 지식 문서 하나의 제목 · 초안 본문(관리자가 넘긴 자료를 읽을 때). 읽기라 확인 전에도 된다 */
    public function showDoc(Bot $bot, string $docKey): JsonResponse
    {
        $doc = KnowledgeDoc::query()->where('bot_id', $bot->id)->where('doc_key', $docKey)->first();
        if ($doc === null) {
            return response()->json(['message' => '문서를 찾을 수 없습니다.'], 404);
        }

        return response()->json(['data' => ['id' => $doc->doc_key, 'title' => $doc->title, 'body' => $doc->body, 'published' => $doc->live_version !== null]]);
    }

    /** diff_versions — 시나리오 하나의 초안 그래프와 운영 판(판 목록 · 판 그래프는 FlowVersionController 를 그대로 쓴다) */
    public function showFlow(Bot $bot, string $flowKey): FlowResource
    {
        return new FlowResource(Flow::query()->where('bot_id', $bot->id)->where('flow_key', $flowKey)->firstOrFail());
    }

    /** save_knowledge(새로) — 지식 문서를 초안으로 넣는다 */
    public function storeDoc(Request $request, Bot $bot, KnowledgeController $docs): JsonResponse
    {
        // 같은 제목 문서가 있으면 — 이 실행이 넣은 초안이면 고치고, 아니면 거절한다(엔터티 · 인텐트 · 시나리오와 같은 규칙)
        $title = trim($this->textField($this->jsonBody($request), 'title'));
        $same = $title === '' ? null : $this->docTitled($bot, $title);
        if ($same !== null) {
            if (! $this->token($request)->made('docs', $same->doc_key)) {
                $this->failWith('title', [$this->docExists($title)]);
            }

            return $docs->update($request, $bot, $same->doc_key)->response();
        }
        $response = $docs->store($request, $bot);
        $key = (string) ($response->getData(true)['data']['id'] ?? '');
        if ($key !== '') {
            $this->token($request)->remember('docs', $key);
        }

        return $response;
    }

    /** save_knowledge(웹 주소 · PDF 주소) — 관리자 화면의 [웹 주소로 넣기]와 같은 길로 초안 문서를 만든다 */
    public function importDoc(Request $request, Bot $bot, KnowledgeController $docs, KnowledgeImporter $importer): JsonResponse
    {
        // 가져온 제목이 이미 있는 문서와 같으면 새 문서를 남기지 않고 거절한다(가져온 뒤에야 제목을 안다)
        $response = DB::transaction(function () use ($request, $bot, $docs, $importer): JsonResponse {
            $response = $docs->importUrl($request, $bot, $importer);
            $made = $response->getData(true)['data'] ?? [];
            $title = trim((string) ($made['title'] ?? ''));
            if ($title !== '' && KnowledgeDoc::query()->where('bot_id', $bot->id)->where('doc_key', '!=', (string) ($made['id'] ?? ''))->where('title', $title)->exists()) {
                $this->failWith('title', [$this->docExists($title)]);
            }

            return $response;
        });
        $key = (string) ($response->getData(true)['data']['id'] ?? '');
        if ($key !== '') {
            $this->token($request)->remember('docs', $key);
        }

        return $response;
    }

    /** save_knowledge(고치기) — 이 실행이 넣은 문서의 초안만 */
    public function updateDoc(Request $request, Bot $bot, string $docKey, KnowledgeController $docs): JsonResponse
    {
        $this->onlyMade($request, 'docs', $docKey, '지식 문서');

        return $docs->update($request, $bot, $docKey)->response();
    }

    /** save_evals — 평가 문장을 더한다(있는 문장은 그대로 둔다) */
    public function addEvals(Request $request, Bot $bot): JsonResponse
    {
        $body = $this->jsonBody($request);
        if (! is_array($body->evals ?? null) || $body->evals === []) {
            $this->failWith('evals', ['evals 에 [문장, 기대] 를 1개 이상 넣어 주세요.']);
        }
        $current = array_values(array_filter($bot->evals ?? [], 'is_array'));
        $seen = [];
        foreach ($current as $row) {
            $seen[(string) ($row[0] ?? '')] = (string) ($row[1] ?? '');
        }
        $errors = [];
        $added = 0;
        foreach ($this->toArray($body->evals) as $i => $row) {
            $q = is_array($row) && is_string($row[0] ?? null) ? trim($row[0]) : '';
            $expect = is_array($row) && is_string($row[1] ?? null) ? trim($row[1]) : '';
            if ($q === '' || mb_strlen($q) > 200 || $expect === '' || mb_strlen($expect) > 80) {
                $errors[] = ($i + 1).'번째: [문장(200자까지), 기대(인텐트 이름 · 문서 · 상담사 · 근거 없음)] 모양이어야 합니다.';

                continue;
            }
            if (array_key_exists($q, $seen)) {
                if ($seen[$q] !== $expect) {
                    $errors[] = "「{$q}」는 이미 기대 「{$seen[$q]}」로 있습니다. 있는 평가 문장은 관리자가 고칩니다.";
                }

                continue;
            }
            $seen[$q] = $expect;
            $current[] = [$q, $expect];
            $added++;
        }
        if ($errors !== []) {
            $this->failWith('evals', $errors);
        }
        if (count($current) > 500) {
            $this->failWith('evals', ['평가 문장은 500개까지 둘 수 있습니다.']);
        }
        $bot->evals = $current;
        $bot->save();

        return response()->json(['data' => ['added' => $added, 'total' => count($current)]]);
    }

    /** run_evals — 평가 세트를 초안(학습 전 예시 포함)으로 돌린다 */
    public function runEvals(Bot $bot, EvalRunner $runner): JsonResponse
    {
        try {
            return response()->json(['data' => $runner->run($bot, draftIntents: true)]);
        } catch (EvalFailed $failed) {
            return response()->json(['message' => $failed->getMessage()], 503);
        }
    }

    private function token(Request $request): AiAgentToken
    {
        $token = $request->attributes->get('ai_agent');
        abort_unless($token instanceof AiAgentToken, 401);

        return $token;
    }

    private function docTitled(Bot $bot, string $title): ?KnowledgeDoc
    {
        return KnowledgeDoc::query()->where('bot_id', $bot->id)->where('title', $title)->orderBy('id')->first();
    }

    private function docExists(string $title): string
    {
        return "이미 있는 지식 문서 「{$title}」는 관리자가 고칩니다. 새 문서만 더할 수 있습니다(같은 제목이면 이 실행이 넣은 초안만 고칩니다).";
    }

    private function onlyMade(Request $request, string $kind, string $key, string $label): void
    {
        if (! $this->token($request)->made($kind, $key)) {
            abort(response()->json(['message' => "이 실행이 만든 {$label}만 고칠 수 있습니다. 관리자가 만든 {$label}는 그대로 둡니다."], 403));
        }
    }

    /**
     * 관리자 화면의 저장과 같은 길(BotController::update)로 저장한다 — 검사 · 릴리스 규칙을 그대로 거친다.
     *
     * @param  array<string, mixed>  $payload
     */
    private function patchBot(Bot $bot, array $payload): void
    {
        $sub = Request::create('/', 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        app(BotController::class)->update($sub, $bot, app(ReleasePublisher::class));
    }

    /** @param  array<string, mixed>  $extra */
    private function saved(Bot $bot, array $extra): JsonResponse
    {
        $bot->refresh();

        return response()->json(['data' => [
            ...$extra,
            'intents' => count($bot->intents ?? []),
            'entities' => count($bot->entities ?? []),
        ]]);
    }
}
