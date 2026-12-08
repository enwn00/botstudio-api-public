<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\BotResource;
use App\Models\Bot;
use App\Models\Flow;
use App\Support\BotLogoImage;
use App\Support\BotNlu;
use App\Support\BotSettings;
use App\Support\ChoiceRules;
use App\Support\GraphValidator;
use App\Support\ReleasePublisher;
use App\Support\SaveRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BotController extends Controller
{
    use ReadsJsonBody;

    public function index(): AnonymousResourceCollection
    {
        return BotResource::collection(Bot::with(['flows', 'publishes'])->orderBy('created_at')->orderBy('id')->get());
    }

    /** 새 봇: 화면이 기본 흐름·템플릿까지 만든 봇 전체를 보낸다(빈 봇·고객센터 기본·샘플 복사 공통). 새 봇의 예시 문장은 학습된 상태로 시작한다. */
    public function store(Request $request, ReleasePublisher $releases): JsonResponse
    {
        $body = $this->jsonBody($request);
        $name = trim($this->textField($body, 'name'));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->failWith('name', ['봇 이름은 1~80자로 넣어 주세요.']);
        }
        $flows = is_array($body->flows ?? null) ? $body->flows : [];
        $entities = BotNlu::normalizeEntities($this->toArray($body->entities ?? []));
        foreach ($flows as $index => $flow) {
            $errors = GraphValidator::saveErrors($flow->graph ?? null, $entities);
            if ($errors !== []) {
                $this->failWith("flows.$index", $errors);
            }
        }
        $intents = BotNlu::train(BotNlu::normalizeIntents($this->toArray($body->intents ?? [])));
        $this->failIfAny('entities', BotNlu::entityErrors($entities));
        $this->failIfAny('intents', BotNlu::intentErrors($intents, $entities));

        // 새 봇(복사 포함)에는 로고를 싣지 않는다 — 로고는 올리기 API 로만 넣는다
        $settings = $this->settingsFrom($body);
        $settings = $settings === null ? null : BotLogoImage::keep($settings, null);

        $bot = DB::transaction(function () use ($body, $name, $flows, $intents, $entities, $settings) {
            $bot = Bot::create([
                'id' => 'b'.Str::lower(Str::random(10)),
                'name' => $name,
                'description' => mb_substr(trim($this->textField($body, 'desc')), 0, 200),
                'channels' => $this->toArray($body->channels ?? ['웹 채팅']),
                'created_on' => now()->toDateString(),
                'intents' => $intents,
                'entities' => $entities,
                'nlu' => [...BotNlu::thresholds(null), 'trainedAt' => now()->toIso8601String()],
                'contexts' => $this->toArray($body->contexts ?? []),
                'evals' => $this->toArray($body->evals ?? []),
                'settings' => $settings,
            ]);
            foreach (array_values($flows) as $position => $flow) {
                $live = $flow->live ?? null;
                Flow::create([
                    'bot_id' => $bot->id,
                    'flow_key' => (string) $flow->id,
                    'name' => (string) $flow->name,
                    'customer_name' => is_string($flow->customerName ?? null) && trim($flow->customerName) !== '' ? mb_substr(trim($flow->customerName), 0, 40) : null,
                    'kind' => in_array($flow->kind ?? '', Flow::KINDS, true) ? $flow->kind : Flow::SCENARIO,
                    'active' => (bool) ($flow->active ?? true) && ! ($flow->archived ?? false),
                    'archived' => (bool) ($flow->archived ?? false),
                    'graph' => $flow->graph,
                    'live_version' => $live ? (int) $live->ver : null,
                    // 공개할 때의 이름 — 내보낸 봇에 공개본 이름이 있으면 그것, 없으면 지금 이름
                    'live_name' => $live ? mb_substr(is_string($live->name ?? null) && $live->name !== '' ? $live->name : (string) $flow->name, 0, 80) : null,
                    'live_graph' => $live ? $live->graph : null,
                    'live_customer_name' => $live && is_string($flow->customerName ?? null) && trim($flow->customerName) !== '' ? mb_substr(trim($flow->customerName), 0, 40) : null,
                    'live_at' => $live ? now() : null,
                    'position' => $position,
                ]);
            }

            return $bot;
        });
        $releases->sync($bot, 'bot_created');

        return (new BotResource($bot->fresh()))->response()->setStatusCode(201);
    }

    /** 봇 설정(이름·설명·채널·인텐트·엔터티·추론 기준·변수·평가 세트·챗봇 페이지 설정) 중 보낸 것만 바꾼다. */
    public function update(Request $request, Bot $bot, ReleasePublisher $releases): BotResource
    {
        $body = $this->jsonBody($request);
        // 저장 충돌 막기 — 인텐트 · 엔터티는 nluBaseRev, 변수는 contextsBaseRev 로 불러온 판을 보낸다(다르면 409, 안 보내면 묻지 않고 저장)
        if (property_exists($body, 'nluBaseRev')) {
            SaveRevision::guard((object) ['baseRev' => $body->nluBaseRev], BotResource::nluRevOf($bot));
        }
        if (property_exists($body, 'contextsBaseRev')) {
            SaveRevision::guard((object) ['baseRev' => $body->contextsBaseRev], BotResource::contextsRevOf($bot));
        }
        if (isset($body->name)) {
            $name = trim($this->textField($body, 'name'));
            if ($name === '' || mb_strlen($name) > 80) {
                $this->failWith('name', ['봇 이름은 1~80자로 넣어 주세요.']);
            }
            $bot->name = $name;
        }
        if (isset($body->desc)) {
            $bot->description = mb_substr(trim($this->textField($body, 'desc')), 0, 200);
        }
        foreach (['channels', 'contexts', 'evals'] as $field) {
            if (property_exists($body, $field)) {
                $bot->{$field} = $this->listFrom($body, $field);
            }
        }
        $this->applyNlu($bot, $body);
        if (property_exists($body, 'settings')) {
            if (property_exists($body, 'settingsBaseRev')) {
                SaveRevision::guard((object) ['baseRev' => $body->settingsBaseRev], BotResource::settingsRevOf($bot));
            }
            $next = $this->settingsFrom($body) ?? [];
            $saved = is_array($bot->settings['tools'] ?? null) ? $bot->settings['tools'] : [];
            // 스킨 · 인트로만 저장할 때 등록 API 도구가 지워지지 않게(도구는 API 도구 화면에서 따로 저장한다)
            if (! array_key_exists('tools', $next) && $saved !== []) {
                $next['tools'] = $saved;
            } elseif (array_key_exists('tools', $next)) {
                // 요청 헤더 값은 잠가서 저장한다 — 비워 보낸 헤더는 저장된 값을 이어 쓴다
                $sealed = BotSettings::sealToolHeaders($next['tools'], $saved);
                $this->failIfAny('settings', $sealed['errors']);
                $next['tools'] = $sealed['tools'];
            }
            // 상담사 연결 문구도 보내지 않았으면 저장된 것을 둔다(스킨 · 인트로만 저장하는 화면이 지우지 않게)
            if (! array_key_exists('handoff', $next) && is_array($bot->settings['handoff'] ?? null)) {
                $next['handoff'] = $bot->settings['handoff'];
            }
            // 로고는 올리기 · 지우기 API 로만 바뀐다 — 보낸 스킨에 있어도 버리고 서버의 것을 둔다
            $bot->settings = BotLogoImage::keep($next, $bot->settings);
        }
        $bot->save();
        // 고객에게 나가는 내용(이름 · 스킨 · 인트로 · 엔터티 · 추론 기준)이 바뀌었을 때만 새 릴리스가 생긴다
        $releases->sync($bot, property_exists($body, 'settings') ? 'settings_saved' : 'bot_saved');

        return new BotResource($bot->fresh());
    }

    /** [학습] — 지금 있는 예시 문장을 모두 추론에 쓰도록 표시하고 학습 시각을 남긴다. 챗봇 페이지에는 학습된 예시만 나간다. */
    public function train(Bot $bot, ReleasePublisher $releases): BotResource
    {
        $bot->intents = BotNlu::train($bot->intents ?? []);
        $bot->nlu = [...BotNlu::thresholds($bot->nlu), 'trainedAt' => now()->toIso8601String()];
        $bot->save();
        $releases->sync($bot, 'trained');

        return new BotResource($bot->fresh());
    }

    /**
     * 인텐트 · 엔터티 · 추론 기준을 검사해서 봇에 넣는다. 둘은 서로 물려 있어(슬롯 → 엔터티) 하나만 보내도 다른 쪽의 저장된 값과 맞춰 본다.
     */
    private function applyNlu(Bot $bot, object $body): void
    {
        $sentIntents = property_exists($body, 'intents');
        $sentEntities = property_exists($body, 'entities');
        if ($sentIntents || $sentEntities) {
            $entities = $sentEntities ? BotNlu::normalizeEntities($this->listFrom($body, 'entities')) : BotNlu::normalizeEntities($bot->entities ?? []);
            $intents = $sentIntents ? BotNlu::normalizeIntents($this->listFrom($body, 'intents'), $bot->intents ?? []) : BotNlu::fromStored($bot->intents ?? []);
            if ($sentEntities) {
                $this->failIfAny('entities', BotNlu::entityErrors($entities));
                $this->failIfAny('entities', $this->removedEntityValueErrors($bot, $entities));
                $bot->entities = $entities;
            }
            $this->failIfAny($sentIntents ? 'intents' : 'entities', BotNlu::intentErrors($intents, $entities));
            if ($sentIntents) {
                $this->failIfAny('intents', $this->removedIntentErrors($bot, array_column($intents, 'name')));
                $bot->intents = $intents;
            }
        }
        if (property_exists($body, 'nlu')) {
            $nlu = is_object($body->nlu) ? $this->toArray($body->nlu) : [];
            $this->failIfAny('nlu', BotNlu::thresholdErrors($nlu));
            $bot->nlu = [...BotNlu::thresholds($bot->nlu), 'ok' => round((float) $nlu['ok'], 2), 'ask' => round((float) $nlu['ask'], 2)];
        }
    }

    /**
     * 시나리오가 시작 인텐트로 쓰고 있는 인텐트는 지울 수 없다.
     *
     * @param  list<string>  $keptNames
     * @return list<string>
     */
    private function removedIntentErrors(Bot $bot, array $keptNames): array
    {
        $removed = array_diff(array_column(BotNlu::fromStored($bot->intents ?? []), 'name'), $keptNames);
        $errors = [];
        foreach ($removed as $name) {
            $users = $bot->flows->filter(fn (Flow $flow): bool => $flow->kind === Flow::SCENARIO && GraphValidator::startIntent($flow->graph) === $name)->pluck('name')->all();
            if ($users !== []) {
                $errors[] = "「{$name}」 인텐트로 시작하는 시나리오가 있어 지울 수 없습니다: ".implode(', ', $users);
            }
        }

        return $errors;
    }

    /**
     * 버튼 선택 보기가 이어 쓰는 엔터티 값은 지울 수 없다(초안 · 공개본 모두) — 지우면 그 보기를 말로 고를 수 없게 된다.
     *
     * @param  list<array<string, mixed>>  $entities
     * @return list<string>
     */
    private function removedEntityValueErrors(Bot $bot, array $entities): array
    {
        $kept = [];
        foreach ($entities as $entity) {
            foreach ($entity['values'] ?? [] as $row) {
                $kept[($entity['id'] ?? '')."\0".($row['value'] ?? '')] = true;
            }
        }
        $names = array_column(BotNlu::normalizeEntities($bot->getAttribute('entities') ?? []), 'name', 'id');
        $errors = [];
        foreach (Flow::query()->where('bot_id', $bot->id)->get() as $flow) {
            foreach ([$flow->getAttribute('graph'), $flow->getAttribute('live_graph')] as $graph) {
                foreach (ChoiceRules::entityLinks($graph) as $link) {
                    $tag = '@'.($names[$link['entity']] ?? $link['entity']).'='.$link['value'];
                    $error = "시나리오 「{$flow->name}」의 보기 「{$link['label']}」에 이은 엔터티 값({$tag})은 지울 수 없습니다";
                    if (! isset($kept[$link['entity']."\0".$link['value']]) && ! in_array($error, $errors, true)) {
                        $errors[] = $error;
                    }
                }
            }
        }

        return $errors;
    }

    /** @return list<mixed> */
    private function listFrom(object $body, string $field): array
    {
        if (! is_array($body->{$field})) {
            $this->failWith($field, ["{$field} 는 배열이어야 합니다."]);
        }

        return $this->toArray($body->{$field});
    }

    /** @param  list<string>  $errors */
    private function failIfAny(string $field, array $errors): void
    {
        if ($errors !== []) {
            $this->failWith($field, $errors);
        }
    }

    /**
     * 챗봇 페이지 설정(스킨 · 인트로)을 검사해서 저장할 배열로 만든다. 보내지 않았으면 null(기본값 사용).
     *
     * @return array{skin?: array<string, mixed>, intro?: array<string, mixed>, tools?: list<array<string, mixed>>, handoff?: array{message: string}}|null
     */
    private function settingsFrom(object $body): ?array
    {
        if (! isset($body->settings)) {
            return null;
        }
        if (! is_object($body->settings)) {
            $this->failWith('settings', ['settings 는 객체여야 합니다.']);
        }
        $settings = $this->toArray($body->settings);
        $this->failIfAny('settings', BotSettings::errors($settings));

        $settings = array_intersect_key($settings, ['skin' => true, 'intro' => true, 'tools' => true, 'handoff' => true]);
        if (isset($settings['skin']['resume'])) {
            $settings['skin']['resume'] = BotSettings::normalizeResume($settings['skin']['resume']);
        }
        if (array_key_exists('handoff', $settings)) {
            $settings['handoff'] = ['message' => trim((string) ($settings['handoff']['message'] ?? ''))];
        }
        if (array_key_exists('tools', $settings)) {
            $settings['tools'] = BotSettings::normalizeTools(is_array($settings['tools']) ? $settings['tools'] : []);
        }

        return $settings;
    }
}
