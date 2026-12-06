<?php

namespace App\Support;

use App\Models\Bot;
use App\Models\Flow;

/**
 * 등록 변수(bots.contexts)를 어디서 쓰는지 — 변수 화면의 「쓰지 않는 변수 지우기」가 쓴다.
 * 흐름 그래프(초안 · 공개본) · 인텐트 · 등록 API 도구 정의의 JSON 에서 이름이 낱말로 나오면(앞뒤가 영문 소문자 · 숫자 · 밑줄이 아님) 쓰는 곳으로 본다.
 * {이름} 자리 · 조건 대상 · 저장 이름 · 도구 입력 · 출력이 모두 잡힌다. 글 속의 같은 낱말에도 걸리므로 늘 「지우지 않는 쪽」으로 틀린다.
 */
class VariableUsage
{
    public const NAME = '/^[a-z][a-z0-9_]{0,40}$/';

    /**
     * 이름마다 쓰는 곳 — 등록 변수 목록 차례대로
     *
     * @return list<array{name: string, used: bool, where: list<string>}>
     */
    public static function ofContexts(Bot $bot): array
    {
        $sources = self::sources($bot);
        $out = [];
        foreach (self::names($bot) as $name) {
            $where = self::whereIn($sources, $name);
            $out[] = ['name' => $name, 'used' => $where !== [], 'where' => $where];
        }

        return $out;
    }

    /** @return list<string> */
    public static function where(Bot $bot, string $name): array
    {
        return self::whereIn(self::sources($bot), $name);
    }

    /** @return list<string> */
    public static function names(Bot $bot): array
    {
        $names = [];
        foreach (self::rows($bot->getAttribute('contexts')) as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * 볼 곳의 이름 → JSON 글
     *
     * @return array<string, string>
     */
    private static function sources(Bot $bot): array
    {
        $json = fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $out = [];
        foreach (Flow::query()->where('bot_id', $bot->id)->orderBy('position')->get() as $flow) {
            $out["흐름 {$flow->name}"] = $json($flow->graph);
            if ($flow->live_graph !== null) {
                $out["흐름 {$flow->name}(공개본)"] = $json($flow->live_graph);
            }
        }
        foreach (self::rows($bot->getAttribute('intents')) as $intent) {
            $out['인텐트 '.(string) ($intent['name'] ?? '')] = $json($intent);
        }
        $settings = $bot->getAttribute('settings');
        foreach (self::rows(is_array($settings) ? ($settings['tools'] ?? null) : null) as $tool) {
            $out['API 도구 '.(string) ($tool['id'] ?? '')] = $json($tool);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $sources
     * @return list<string>
     */
    private static function whereIn(array $sources, string $name): array
    {
        $re = '/(?<![a-z0-9_])'.preg_quote($name, '/').'(?![a-z0-9_])/';

        return array_keys(array_filter($sources, fn (string $text): bool => preg_match($re, $text) === 1));
    }

    /**
     * JSON 칸에 저장된 목록에서 객체 줄만
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }
}
