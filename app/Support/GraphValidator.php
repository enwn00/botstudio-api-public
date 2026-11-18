<?php

namespace App\Support;

/**
 * 서버가 다시 보는 그래프 검사(저장·공개 공통). 화면 검사(프론트 rules.ts)는 안내용이고, 여기서 막은 것은 저장되지 않는다.
 * 지금은 구조·연결·공개 필수 조건만 본다 — 전체 규칙 이전은 docs/작업_현황.md 의 후속 과제.
 */
final class GraphValidator
{
    public const TYPES = ['start', 'message', 'choice', 'form', 'list', 'condition', 'set', 'jump', 'end', 'tool', 'handoff', 'doc'];

    public const PARTS = ['member_find', 'reservation_list', 'reservation_change'];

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

    /** @param list<string> $flowKeys 같은 봇의 흐름 키 @return list<string> 공개를 막는 오류 */
    public static function publishErrors(object $graph, array $flowKeys, string $selfKey, string $kind): array
    {
        $errors = self::structureErrors($graph);
        if ($errors !== []) {
            return $errors;
        }
        foreach ($graph->nodes as $node) {
            $title = '「'.($node->title ?? $node->id).'」';
            $cfg = (object) ($node->cfg ?? new \stdClass);
            if ($node->type === 'start' && $kind === '일반' && (string) ($cfg->intent ?? '') === '') {
                $errors[] = "{$title}: 시작 인텐트를 고르세요";
            }
            if ($node->type === 'tool' && ! in_array($cfg->part ?? '', self::PARTS, true)) {
                $errors[] = "{$title}: 부품이 없습니다";
            }
            if ($node->type === 'jump') {
                $target = (string) ($cfg->flow ?? '');
                if ($target === '' || ! in_array($target, $flowKeys, true) || $target === $selfKey) {
                    $errors[] = "{$title}: 넘어갈 흐름이 올바르지 않습니다";
                }
            }
        }

        return $errors;
    }
}
