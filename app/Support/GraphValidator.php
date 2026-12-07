<?php

namespace App\Support;

use App\Models\Flow;

/**
 * 서버가 다시 보는 그래프 검사(저장·공개 공통). 화면 검사(관리자 페이지의 rules.ts)는 안내용이고, 여기서 막은 것은 저장되지 않는다.
 * 구조·연결과, 고객 대화가 깨지는 것만 본다: 없는 도구·빈 필수 입력, 없는 인텐트·겹치는 시작 인텐트,
 * 공개 안 된(꺼진) 시나리오로 넘어가기, 공개 안 된 모듈·돌고 도는 호출.
 */
final class GraphValidator
{
    public const TYPES = ['start', 'message', 'choice', 'form', 'list', 'web', 'chart', 'condition', 'set', 'jump', 'end', 'tool', 'handoff', 'doc', 'module'];

    /** API 도구와 그 필수 입력 이름. 화면의 catalog.ts(PARTS · 예시 API 도구 SAMPLE_TOOLS)와 같다. */
    public const PARTS = [
        'member_find' => ['회원 유형'],
        'reservation_list' => ['회원번호'],
        'reservation_change' => ['예약번호', '바꿀 이용일시'],
        'reservation_create' => ['회원번호', '지점', '회의실 종류', '이용일', '시작 시간'],
        'sample_coupon' => ['쿠폰 번호'],
        'sample_company' => [],
        'sample_regions' => [],
        'sample_branches' => ['지역'],
        'sample_dates' => ['지점'],
        'sample_address' => ['검색어'],
        'sample_daily_orders' => [],
    ];

    /**
     * 봇이 등록한 API 도구의 필수 입력 이름(도구 아이디 → 이름 목록).
     *
     * @return array<string, list<string>>
     */
    public static function botToolInputs(?array $settings): array
    {
        $out = [];
        foreach (BotSettings::normalizeTools(is_array($settings['tools'] ?? null) ? $settings['tools'] : []) as $tool) {
            $out[$tool['id']] = array_values(array_column(array_filter($tool['inputs'], fn (array $i): bool => $i['req']), 'label'));
        }

        return $out;
    }

    /** 그래프의 시작 노드가 가리키는 인텐트 이름(없으면 빈 문자열). */
    public static function startIntent(mixed $graph): string
    {
        foreach (is_object($graph) && is_array($graph->nodes ?? null) ? $graph->nodes : [] as $node) {
            if (is_object($node) && ($node->type ?? '') === 'start') {
                return (string) ($node->cfg->intent ?? '');
            }
        }

        return '';
    }

    /** @return list<string> 저장을 막는 구조 오류 */
    public static function structureErrors(mixed $graph): array
    {
        if (! is_object($graph) || ! isset($graph->nodes, $graph->edges) || ! is_array($graph->nodes) || ! is_array($graph->edges)) {
            return ['그래프에는 nodes·edges 배열이 있어야 합니다.'];
        }
        $errors = [];
        $ids = [];
        foreach ($graph->nodes as $index => $node) {
            if (! is_object($node) || ! isset($node->id, $node->type) || ! is_string($node->id)) {
                $errors[] = ($index + 1).'번째 노드에 id·type 이 없습니다.';

                continue;
            }
            if (! in_array($node->type, self::TYPES, true)) {
                $errors[] = "알 수 없는 노드 종류: {$node->type}";
            }
            if (isset($ids[$node->id])) {
                $errors[] = "노드 id 가 겹칩니다: {$node->id}";
            }
            $ids[$node->id] = true;
        }
        $outlets = [];
        foreach ($graph->edges as $edge) {
            if (! is_object($edge) || ! isset($edge->from, $edge->to, $edge->port)) {
                $errors[] = '연결에 from·port·to 가 없습니다.';

                continue;
            }
            if (! isset($ids[$edge->from], $ids[$edge->to])) {
                $errors[] = "없는 노드를 잇는 연결이 있습니다: {$edge->from} → {$edge->to}";
            }
            $outlet = $edge->from.'|'.$edge->port;
            if (isset($outlets[$outlet])) {
                $errors[] = "한 출구에 연결이 두 개입니다: {$edge->port}";
            }
            $outlets[$outlet] = true;
        }
        $starts = count(array_filter($graph->nodes, fn ($node) => is_object($node) && ($node->type ?? '') === 'start'));
        if ($starts !== 1) {
            $errors[] = '시작 노드는 정확히 하나여야 합니다.';
        }

        return $errors;
    }

    /**
     * 저장을 막는 오류 — 구조 오류에 노드 설정의 저장 규칙(목록 노드의 상한 · 틀 · CSS 는 ListRules, 웹 콘텐츠의 주소 · 선택자 · 상한은 WebRules, 입력 폼의 이름 · 겹침 · 상한은 FormRules)을 더한다.
     * 테스트 탭(미리보기)은 구조만 본다(만드는 중인 설정도 돌려 볼 수 있게 — 대화 실행 서비스가 그릴 때 다시 거른다).
     *
     * 값 설정 여러 줄과 노드의 「들어갈 때 비우기」는 SetRules.
     *
     * 버튼 선택 보기의 동의어 · 엔터티 값 · 대답 표시는 ChoiceRules — $entities(봇의 엔터티)를 주면 이은 엔터티 값이 봇에 있는지도 본다.
     *
     * @param  list<array<string, mixed>>|null  $entities
     * @return list<string>
     */
    public static function saveErrors(mixed $graph, ?array $entities = null): array
    {
        $errors = self::structureErrors($graph);
        if ($errors !== []) {
            return $errors;
        }
        foreach ($graph->nodes as $node) {
            $name = '「'.($node->title ?? $node->id).'」';
            if (($node->type ?? '') === 'list') {
                $errors = [...$errors, ...ListRules::errors($node->cfg ?? null, $name)];
            }
            if (($node->type ?? '') === 'web') {
                $errors = [...$errors, ...WebRules::errors($node->cfg ?? null, $name)];
            }
            if (($node->type ?? '') === 'chart') {
                $errors = [...$errors, ...ChartRules::errors($node->cfg ?? null, $name)];
            }
            if (($node->type ?? '') === 'form') {
                $errors = [...$errors, ...FormRules::errors($node->cfg ?? null, $name)];
            }
            if (($node->type ?? '') === 'choice') {
                $errors = [...$errors, ...ChoiceRules::errors($node->cfg ?? null, $name, $entities)];
            }
            // 값 설정 줄 · 들어갈 때 비우기(4-CTX) — 옛 { key, value } 값 설정은 지금처럼 막지 않는다
            $errors = [...$errors, ...SetRules::errors($node, $name)];
        }

        return $errors;
    }

    /**
     * 그래프가 「모듈 호출」 노드로 부르는 모듈 키들.
     *
     * @return list<string>
     */
    public static function moduleCalls(mixed $graph): array
    {
        $calls = [];
        foreach (is_object($graph) && is_array($graph->nodes ?? null) ? $graph->nodes : [] as $node) {
            if (is_object($node) && ($node->type ?? '') === 'module' && (string) ($node->cfg->module ?? '') !== '') {
                $calls[(string) $node->cfg->module] = true;
            }
        }

        return array_map('strval', array_keys($calls));
    }

    /**
     * 같은 인텐트로 시작하면서 이미 공개되어 켜져 있는 다른 시나리오의 이름(없으면 null).
     * 대화는 인텐트 하나에 시나리오 하나만 고르므로, 둘이 되면 뒤의 것은 고객에게 나가지 않는다.
     *
     * @param  list<array{key: string, name: string, kind: string, active: bool, live: ?object}>  $flows
     */
    public static function liveScenarioStartingWith(string $intent, string $exceptKey, array $flows): ?string
    {
        foreach ($flows as $other) {
            if ($other['key'] !== $exceptKey && $other['kind'] === Flow::SCENARIO && $other['active'] && $other['live'] !== null && self::startIntent($other['live']) === $intent) {
                return $other['name'];
            }
        }

        return null;
    }

    /**
     * 「문서 검색」 노드들이 찾을 문서(지식 문서 키). 비워 둔 노드는 공개된 문서 전부에서 찾으므로 넣지 않는다.
     *
     * @return list<string>
     */
    public static function docSources(mixed $graph): array
    {
        $keys = [];
        foreach (is_object($graph) && is_array($graph->nodes ?? null) ? $graph->nodes : [] as $node) {
            if (is_object($node) && ($node->type ?? null) === 'doc') {
                foreach ((array) ($node->cfg->sources ?? []) as $key) {
                    $keys[(string) $key] = true;
                }
            }
        }

        return array_map('strval', array_keys($keys));
    }

    /**
     * 공개를 막는 오류. 고객에게는 운영 버전만 나가므로, 다른 흐름은 운영 그래프(live)와 사용 여부를 기준으로 본다.
     *
     * @param  list<array{key: string, name: string, kind: string, active: bool, live: ?object}>  $flows  같은 봇의 흐름 전부(자기 포함)
     * @param  list<string>  $intentNames  같은 봇의 인텐트 이름
     * @param  list<string>|null  $publishedDocs  같은 봇의 공개된 지식 문서 키. null 이면 「문서 검색」 노드를 보지 않는다
     * @return list<string>
     */
    /**
     * @param  array<string, list<string>>  $toolInputs  봇이 등록한 API 도구와 그 필수 입력 이름(PARTS 와 함께 본다)
     * @param  list<array<string, mixed>>|null  $entities  봇의 엔터티 — 보기에 이은 엔터티 값이 봇에 있는지 본다
     */
    public static function publishErrors(object $graph, string $selfKey, string $kind, array $flows, array $intentNames, ?array $publishedDocs = null, array $toolInputs = [], ?array $entities = null): array
    {
        $errors = self::saveErrors($graph, $entities);
        if ($errors !== []) {
            return $errors;
        }
        $byKey = array_column($flows, null, 'key');
        foreach ($graph->nodes as $node) {
            $title = '「'.($node->title ?? $node->id).'」';
            $cfg = (object) ($node->cfg ?? new \stdClass);
            if ($node->type === 'start' && $kind === Flow::SCENARIO) {
                $intent = (string) ($cfg->intent ?? '');
                if ($intent === '') {
                    $errors[] = "{$title}: 시작 인텐트를 고르세요";
                } elseif (! in_array($intent, $intentNames, true)) {
                    $errors[] = "{$title}: 「{$intent}」 인텐트가 없습니다";
                } elseif (($byKey[$selfKey]['active'] ?? true) && ($other = self::liveScenarioStartingWith($intent, $selfKey, $flows)) !== null) {
                    $errors[] = "{$title}: 「{$intent}」 인텐트로 시작하는 시나리오가 이미 공개되어 있습니다(「{$other}」). 한 인텐트에는 시나리오 하나만 공개할 수 있습니다";
                }
            }
            if ($node->type === 'form') {
                $errors = [...$errors, ...FormRules::publishErrors($node->cfg ?? null, $title)];
            }
            if ($node->type === 'chart') {
                $errors = [...$errors, ...ChartRules::publishErrors($node->cfg ?? null, $title)];
            }
            if ($node->type === 'tool') {
                $required = $toolInputs[(string) ($cfg->part ?? '')] ?? self::PARTS[(string) ($cfg->part ?? '')] ?? null;
                if ($required === null) {
                    $errors[] = "{$title}: API 도구가 없습니다";
                } else {
                    $inputs = (array) ($cfg->inputs ?? []);
                    foreach ($required as $label) {
                        if (trim((string) ($inputs[$label] ?? '')) === '') {
                            $errors[] = "{$title}: 필수 입력 「{$label}」에 넣을 변수가 연결되지 않았습니다";
                        }
                    }
                }
            }
            if ($node->type === 'doc' && $publishedDocs !== null) {
                foreach ((array) ($cfg->sources ?? []) as $key) {
                    if (! in_array((string) $key, $publishedDocs, true)) {
                        $errors[] = "{$title}: 찾을 문서 「{$key}」가 없거나 아직 공개되지 않았습니다. 지식 화면에서 문서를 공개하거나 노드에서 빼 주세요";
                    }
                }
            }
            if ($node->type === 'jump') {
                $target = $byKey[(string) ($cfg->flow ?? '')] ?? null;
                if ($target === null || $target['key'] === $selfKey || $target['kind'] === Flow::MODULE) {
                    $errors[] = "{$title}: 넘어갈 시나리오가 올바르지 않습니다";
                } elseif ($target['live'] === null) {
                    $errors[] = "{$title}: 넘어갈 시나리오 「{$target['name']}」 공개 전입니다. 그 시나리오를 먼저 공개하세요";
                } elseif (! $target['active']) {
                    $errors[] = "{$title}: 넘어갈 시나리오 「{$target['name']}」 사용이 꺼져 있습니다. 켜거나 다른 시나리오로 바꾸세요";
                }
            }
            if ($node->type === 'module') {
                $target = $byKey[(string) ($cfg->module ?? '')] ?? null;
                if ($target === null || $target['kind'] !== Flow::MODULE || $target['key'] === $selfKey) {
                    $errors[] = "{$title}: 부를 모듈을 고르세요";
                } elseif ($target['live'] === null) {
                    $errors[] = "{$title}: 「{$target['name']}」 모듈이 아직 공개되지 않았습니다. 모듈을 먼저 공개하세요";
                } elseif (self::reaches($target['key'], $selfKey, $byKey)) {
                    $errors[] = "{$title}: 모듈이 돌고 돌아 자기 자신을 부릅니다";
                }
            }
        }
        if ($kind === Flow::MODULE && array_filter($graph->nodes, fn ($node): bool => $node->type === 'end') === []) {
            $errors[] = '모듈에는 종료 노드가 하나 이상 있어야 부른 곳으로 돌아갑니다';
        }

        return $errors;
    }

    /**
     * $from 모듈이 (직접 또는 다른 모듈을 거쳐) $target 을 부르는가.
     *
     * @param  array<string, array{key: string, name: string, kind: string, active: bool, live: ?object}>  $byKey
     * @param  array<string, true>  $seen
     */
    private static function reaches(string $from, string $target, array $byKey, array $seen = []): bool
    {
        if (isset($seen[$from])) {
            return false;
        }
        $seen[$from] = true;
        foreach (self::moduleCalls($byKey[$from]['live'] ?? null) as $next) {
            if ($next === $target || self::reaches($next, $target, $byKey, $seen)) {
                return true;
            }
        }

        return false;
    }
}
