<?php

namespace App\Support;

/**
 * 버튼 선택 노드 보기의 말로 고르기 필드(동의어 · 엔터티 값 · 설명 · 대답 표시) 저장 규칙 — 대화 실행 서비스 · 관리자 화면의
 * rules.ts(choiceCfgErrors)와 같은 상한 · 문장. 견줄 때는 띄어쓰기 · 문장부호 · 대소문자를 보지 않는다(실행 서비스가 말과 견주는 꼴과 같게).
 */
class ChoiceRules
{
    public const LIMITS = ['syn' => 10, 'synText' => 30, 'desc' => 100, 'skipText' => 200];

    /**
     * @param  list<array<string, mixed>>|null  $entities  봇의 엔터티(BotNlu::normalizeEntities 꼴). null 이면 엔터티 값이 봇에 있는지는 보지 않는다
     * @return list<string>
     */
    public static function errors(mixed $cfg, string $T, ?array $entities = null): array
    {
        $L = self::LIMITS;
        $options = is_object($cfg) && is_array($cfg->options ?? null) ? array_values(array_filter($cfg->options, 'is_object')) : [];
        $errors = [];
        // 값이 있으면 묻지 않기 — 켜기 · 끄기, 건너뛸 때 문구 길이(실행 서비스 rules.ts 와 같은 차례 · 문장)
        if (is_object($cfg) && property_exists($cfg, 'skipIfSet') && ! is_bool($cfg->skipIfSet)) {
            $errors[] = "{$T}: 「이미 값이 있으면 묻지 않기」 설정은 켜기 · 끄기만 됩니다";
        }
        if (is_object($cfg) && property_exists($cfg, 'skipText') && (! is_string($cfg->skipText) || mb_strlen($cfg->skipText) > $L['skipText'])) {
            $errors[] = "{$T}: 건너뛸 때 문구는 {$L['skipText']}자까지입니다";
        }
        if (is_object($cfg) && property_exists($cfg, 'suggest') && ! is_bool($cfg->suggest)) {
            $errors[] = "{$T}: 「제안만」 설정은 켜기 · 끄기만 됩니다";
        }
        $owner = [];
        $clash = [];
        $seenEntity = [];
        $answers = [];
        foreach ($options as $i => $option) {
            $label = is_scalar($option->label ?? null) ? (string) $option->label : '';
            $at = "{$T} 보기 「{$label}」";
            $syn = property_exists($option, 'syn') ? (is_array($option->syn) ? array_values($option->syn) : null) : [];
            if ($syn === null) {
                $errors[] = "{$at}의 동의어는 목록이어야 합니다";
            } else {
                if (count($syn) > $L['syn']) {
                    $errors[] = "{$at}의 동의어는 {$L['syn']}개까지입니다";
                }
                foreach ($syn as $word) {
                    $text = is_scalar($word) ? trim((string) $word) : '';
                    if (! is_string($word) || $text === '' || mb_strlen($text) > $L['synText']) {
                        $errors[] = "{$at}의 동의어 「{$text}」: 1~{$L['synText']}자로 적어 주세요";
                    }
                }
            }
            // 이름 · 동의어가 두 보기에 들어 있으면 그 말로는 고를 수 없다
            $words = array_unique(array_filter(array_map(fn (mixed $w): string => self::flat($w), [$label, ...($syn ?? [])]), fn (string $w): bool => $w !== ''));
            foreach ($words as $word) {
                if (! array_key_exists($word, $owner)) {
                    $owner[$word] = $i;
                } elseif ($owner[$word] !== $i) {
                    $clash[$word] = array_values(array_unique([...($clash[$word] ?? [$owner[$word]]), $i]));
                }
            }
            if (isset($option->entity)) {
                $id = is_object($option->entity) && is_scalar($option->entity->id ?? null) ? (string) $option->entity->id : '';
                $value = is_object($option->entity) && is_scalar($option->entity->value ?? null) ? (string) $option->entity->value : '';
                $def = null;
                foreach ($entities ?? [] as $entity) {
                    if (($entity['id'] ?? null) === $id && ($entity['type'] ?? 'list') === 'list') {
                        $def = $entity;
                    }
                }
                $tag = '@'.($def['name'] ?? $id).'='.$value;
                $known = $def !== null && in_array($value, array_column($def['values'] ?? [], 'value'), true);
                if ($entities !== null && ! $known) {
                    $errors[] = "{$at}: 봇에 없는 엔터티 값({$tag})을 이었습니다";
                } elseif (isset($seenEntity[$id."\0".$value])) {
                    $errors[] = "{$T}: 두 보기에 같은 엔터티 값({$tag})을 이었습니다";
                } else {
                    $seenEntity[$id."\0".$value] = $i;
                }
            }
            if (property_exists($option, 'desc') && mb_strlen(is_scalar($option->desc) ? (string) $option->desc : '') > $L['desc']) {
                $errors[] = "{$at}의 설명은 {$L['desc']}자까지입니다";
            }
            $answer = $option->answer ?? null;
            if ($answer !== null && $answer !== '') {
                if ($answer !== 'yes' && $answer !== 'no') {
                    $errors[] = "{$at}의 대답 표시는 「네」 · 「아니요」 중 하나만 고를 수 있습니다";
                } elseif (($answers[$answer] = ($answers[$answer] ?? 0) + 1) === 2) {
                    $errors[] = "{$T}: 「".($answer === 'yes' ? '네' : '아니요').'」로 받는 보기는 하나만 둘 수 있습니다';
                }
            }
        }
        foreach ($clash as $word => $who) {
            $names = implode(' · ', array_map(fn (int $i): string => '「'.(is_scalar($options[$i]->label ?? null) ? (string) $options[$i]->label : '').'」', $who));
            $first = $options[$who[0]];
            $shown = $word;
            foreach ([$first->label ?? '', ...(is_array($first->syn ?? null) ? $first->syn : [])] as $w) {
                if (self::flat($w) === $word) {
                    $shown = (string) $w;
                    break;
                }
            }
            $errors[] = "{$T}: {$names} 보기에 같은 말(「{$shown}」)이 들어 있습니다";
        }
        if (is_object($cfg) && property_exists($cfg, 'elseFirst') && ! is_bool($cfg->elseFirst)) {
            $errors[] = "{$T}: 「못 고른 말은 그 외로」 설정은 켜기 · 끄기만 됩니다";
        }

        return $errors;
    }

    /**
     * 그래프의 버튼 선택 보기가 이은 엔터티 값 — 엔터티 값을 지울 때 막으려고.
     *
     * @return list<array{entity: string, value: string, label: string}>
     */
    public static function entityLinks(mixed $graph): array
    {
        $links = [];
        foreach (is_object($graph) && is_array($graph->nodes ?? null) ? $graph->nodes : [] as $node) {
            if (! is_object($node) || ($node->type ?? '') !== 'choice' || ! is_object($node->cfg ?? null) || ! is_array($node->cfg->options ?? null)) {
                continue;
            }
            foreach ($node->cfg->options as $option) {
                if (is_object($option) && is_object($option->entity ?? null) && is_scalar($option->entity->id ?? null) && is_scalar($option->entity->value ?? null)) {
                    $links[] = ['entity' => (string) $option->entity->id, 'value' => (string) $option->entity->value, 'label' => is_scalar($option->label ?? null) ? (string) $option->label : ''];
                }
            }
        }

        return $links;
    }

    private static function flat(mixed $text): string
    {
        return mb_strtolower((string) preg_replace('/[\s.,!~…·"\'「」()?？]+/u', '', is_scalar($text) ? (string) $text : ''));
    }
}
