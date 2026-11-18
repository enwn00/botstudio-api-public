<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\BotResource;
use App\Models\Bot;
use App\Models\Flow;
use App\Support\BotSettings;
use App\Support\GraphValidator;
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

    /** 새 봇: 프론트가 시스템 흐름·템플릿까지 만든 봇 전체를 보낸다(빈 봇·고객센터 기본·샘플 복사 공통). */
    public function store(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        $name = trim((string) ($body->name ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->failWith('name', ['봇 이름은 1~80자로 넣어 주세요.']);
        }
        $flows = is_array($body->flows ?? null) ? $body->flows : [];
        foreach ($flows as $index => $flow) {
            $errors = GraphValidator::structureErrors($flow->graph ?? null);
            if ($errors !== []) {
                $this->failWith("flows.$index", $errors);
            }
        }

        $bot = DB::transaction(function () use ($body, $name, $flows) {
            $bot = Bot::create([
                'id' => 'b'.Str::lower(Str::random(10)),
                'name' => $name,
                'description' => mb_substr(trim((string) ($body->desc ?? '')), 0, 200),
                'channels' => $this->toArray($body->channels ?? ['웹 채팅']),
                'created_on' => now()->toDateString(),
                'intents' => $this->toArray($body->intents ?? []),
                'contexts' => $this->toArray($body->contexts ?? []),
                'evals' => $this->toArray($body->evals ?? []),
                'settings' => $this->settingsFrom($body),
            ]);
            foreach (array_values($flows) as $position => $flow) {
                $live = $flow->live ?? null;
                Flow::create([
                    'bot_id' => $bot->id,
                    'flow_key' => (string) $flow->id,
                    'name' => (string) $flow->name,
                    'kind' => in_array($flow->kind ?? '', Flow::KINDS, true) ? $flow->kind : '일반',
                    'active' => (bool) ($flow->active ?? true),
                    'graph' => $flow->graph,
                    'live_version' => $live ? (int) $live->ver : null,
                    'live_graph' => $live ? $live->graph : null,
                    'live_at' => $live ? now() : null,
                    'position' => $position,
                ]);
            }

            return $bot;
        });

        return (new BotResource($bot->fresh()))->response()->setStatusCode(201);
    }

    /** 봇 설정(이름·설명·채널·인텐트·컨텍스트·평가 세트·챗봇 페이지 설정) 중 보낸 것만 바꾼다. */
    public function update(Request $request, Bot $bot): BotResource
    {
        $body = $this->jsonBody($request);
        if (isset($body->name)) {
            $name = trim((string) $body->name);
            if ($name === '' || mb_strlen($name) > 80) {
                $this->failWith('name', ['봇 이름은 1~80자로 넣어 주세요.']);
            }
            $bot->name = $name;
        }
        if (isset($body->desc)) {
            $bot->description = mb_substr(trim((string) $body->desc), 0, 200);
        }
        foreach (['channels', 'intents', 'contexts', 'evals'] as $field) {
            if (property_exists($body, $field)) {
                if (! is_array($body->{$field})) {
                    $this->failWith($field, ["{$field} 는 배열이어야 합니다."]);
                }
                $bot->{$field} = $this->toArray($body->{$field});
            }
        }
        if (property_exists($body, 'settings')) {
            $bot->settings = $this->settingsFrom($body);
        }
        $bot->save();

        return new BotResource($bot->fresh());
    }

    /**
     * 챗봇 페이지 설정(스킨 · 인트로)을 검사해서 저장할 배열로 만든다. 보내지 않았으면 null(기본값 사용).
     *
     * @return array{skin?: array<string, mixed>, intro?: array<string, mixed>}|null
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
        $errors = BotSettings::errors($settings);
        if ($errors !== []) {
            $this->failWith('settings', $errors);
        }

        return array_intersect_key($settings, ['skin' => true, 'intro' => true]);
    }
}
