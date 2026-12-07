<?php

namespace App\Support;

/**
 * 추론에 쓰는 봇 데이터 — 인텐트의 예시 문장 · 엔터티 · 확신 기준 — 의 모양을 맞추고 검사한다.
 * 화면이 무엇을 보내든 저장되는 모양과 「학습됨」 여부는 여기서 정한다.
 */
final class BotNlu
{
    /** 화면과 챗봇이 함께 쓰는 기본 엔터티(날짜 · 시간 …). 저장하지 않고 이름만 맞춘다. */
    public const SYSTEM_ENTITIES = ['sys.period', 'sys.date', 'sys.time', 'sys.number', 'sys.phone', 'sys.bizno', 'sys.email'];

    public const ENTITY_TYPES = ['list', 'regex'];

    private const ENTITY_ID = '/^[a-z][a-z0-9_]{0,30}$/';

    private const VARIABLE_NAME = '/^[a-z][a-z0-9_]{0,40}$/';

    /**
     * 확신 기준(ok 이상이면 바로 시작) · 되묻기 기준(ask 이상이면 되묻는다) · 마지막 학습 시각.
     *
     * @param  array<string, mixed>|null  $saved
     * @return array{ok: float, ask: float, trainedAt: ?string}
     */
    public static function thresholds(?array $saved): array
    {
        return [
            'ok' => is_numeric($saved['ok'] ?? null) ? (float) $saved['ok'] : 0.6,
            'ask' => is_numeric($saved['ask'] ?? null) ? (float) $saved['ask'] : 0.4,
            'trainedAt' => isset($saved['trainedAt']) ? (string) $saved['trainedAt'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $nlu
     * @return list<string>
     */
    public static function thresholdErrors(array $nlu): array
    {
        $ok = $nlu['ok'] ?? null;
        $ask = $nlu['ask'] ?? null;
        if (! is_numeric($ok) || ! is_numeric($ask) || $ok <= 0 || $ok > 1 || $ask <= 0 || $ask > 1) {
            return ['확신 기준과 되묻기 기준은 0보다 크고 1 이하인 숫자로 넣어 주세요.'];
        }

        return $ask < $ok ? [] : ['되묻기 기준은 확신 기준보다 낮아야 합니다.'];
    }

    /**
     * 「말풍선에서 가림」(echoHide)은 켠 엔터티에만 둔다 — 고객이 친 말풍선에서 이 엔터티 값을 가린다(값은 그대로 쓴다)
     *
     * @param  list<mixed>  $entities
     * @return list<array{id: string, name: string, desc: string, type: string, values: list<array{value: string, synonyms: list<string>}>, pattern: string}>
     */
    public static function normalizeEntities(array $entities): array
    {
        return array_values(array_map(function (mixed $entity): array {
            $entity = is_array($entity) ? $entity : [];
            $values = array_map(function (mixed $row): array {
                $row = is_array($row) ? $row : [];
                $value = trim((string) ($row['value'] ?? ''));
                $synonyms = array_map(fn (mixed $word): string => trim((string) $word), is_array($row['synonyms'] ?? null) ? $row['synonyms'] : []);

                return ['value' => $value, 'synonyms' => array_values(array_unique(array_filter($synonyms, fn (string $word): bool => $word !== '' && $word !== $value)))];
            }, is_array($entity['values'] ?? null) ? $entity['values'] : []);

            return [
                'id' => trim((string) ($entity['id'] ?? '')),
                'name' => trim((string) ($entity['name'] ?? '')),
                'desc' => mb_substr(trim((string) ($entity['desc'] ?? '')), 0, 200),
                'type' => (string) ($entity['type'] ?? 'list'),
                'values' => array_values($values),
                'pattern' => (string) ($entity['pattern'] ?? ''),
                ...(($entity['echoHide'] ?? false) === true ? ['echoHide' => true] : []),
            ];
        }, $entities));
    }

    /**
     * @param  list<array{id: string, name: string, type: string, values: list<array{value: string, synonyms: list<string>}>, pattern: string}>  $entities
     * @return list<string>
     */
    public static function entityErrors(array $entities): array
    {
        $errors = [];
        $seen = [];
        foreach ($entities as $entity) {
            $label = '「'.($entity['name'] !== '' ? $entity['name'] : $entity['id']).'」';
            if (! preg_match(self::ENTITY_ID, $entity['id'])) {
                $errors[] = "엔터티 ID 「{$entity['id']}」: 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄만 쓸 수 있습니다.";
            } elseif (isset($seen[$entity['id']])) {
                $errors[] = "엔터티 ID가 겹칩니다: {$entity['id']}";
            }
            $seen[$entity['id']] = true;
            if ($entity['name'] === '' || mb_strlen($entity['name']) > 40) {
                $errors[] = "엔터티 {$entity['id']}: 이름은 1~40자로 넣어 주세요.";
            }
            if (! in_array($entity['type'], self::ENTITY_TYPES, true)) {
                $errors[] = "{$label}: 종류는 목록(list)이나 정규식(regex)이어야 합니다.";
            } elseif ($entity['type'] === 'regex') {
                $errors = [...$errors, ...self::patternErrors($label, $entity['pattern'])];
            } else {
                $errors = [...$errors, ...self::valueErrors($label, $entity['values'])];
            }
        }

        return $errors;
    }

    /**
     * 인텐트를 저장할 모양으로 맞춘다. 예시 문장이 「학습됨」인지는 보낸 값이 아니라 지금 저장된 값으로 정한다
     * — 새로 넣은 예시는 학습(train)을 거쳐야 추론에 쓰인다.
     *
     * @param  list<mixed>  $intents  화면이 보낸 인텐트
     * @param  list<mixed>  $stored  지금 저장된 인텐트
     * @return list<array{name: string, desc: string, examples: list<array{text: string, trained: bool}>, slots: list<array{name: string, entity: string}>, answer: string, refuse?: true}>
     */
    public static function normalizeIntents(array $intents, array $stored = []): array
    {
        $trained = [];
        foreach (self::fromStored($stored) as $intent) {
            foreach ($intent['examples'] as $example) {
                if ($example['trained']) {
                    $trained[$intent['name']][$example['text']] = true;
                }
            }
        }

        return array_values(array_map(function (mixed $intent) use ($trained): array {
            $intent = is_array($intent) ? $intent : [];
            $name = trim((string) ($intent['name'] ?? ''));
            $texts = [];
            foreach (is_array($intent['examples'] ?? null) ? $intent['examples'] : [] as $example) {
                $text = trim((string) (is_array($example) ? ($example['text'] ?? '') : $example));
                if ($text !== '') {
                    $texts[$text] = true;
                }
            }
            $slots = array_map(fn (mixed $slot): array => [
                'name' => trim((string) (is_array($slot) ? ($slot['name'] ?? '') : '')),
                'entity' => trim((string) (is_array($slot) ? ($slot['entity'] ?? '') : '')),
            ], is_array($intent['slots'] ?? null) ? $intent['slots'] : []);

            return [
                'name' => $name,
                'desc' => mb_substr(trim((string) ($intent['desc'] ?? '')), 0, 200),
                'examples' => array_map(fn (string $text): array => ['text' => $text, 'trained' => isset($trained[$name][$text])], array_map('strval', array_keys($texts))),
                'slots' => array_values($slots),
                'answer' => trim((string) ($intent['answer'] ?? '')),
                // 거절 · 범위 밖 인텐트(고칠목록 E-2) — 켤 때만 둔다(옛 인텐트 · 릴리스 모양은 그대로)
                ...(($intent['refuse'] ?? false) === true ? ['refuse' => true] : []),
            ];
        }, $intents));
    }

    /**
     * 저장된 인텐트를 읽을 때 쓴다 — 빠진 칸을 기본값으로 채운다.
     *
     * @param  list<mixed>  $stored
     * @return list<array{name: string, desc: string, examples: list<array{text: string, trained: bool}>, slots: list<array{name: string, entity: string}>, answer: string, refuse?: true}>
     */
    public static function fromStored(array $stored): array
    {
        return array_values(array_map(function (mixed $intent): array {
            $intent = is_array($intent) ? $intent : [];
            $examples = array_map(
                fn (array $example): array => ['text' => (string) ($example['text'] ?? ''), 'trained' => (bool) ($example['trained'] ?? false)],
                array_filter(is_array($intent['examples'] ?? null) ? $intent['examples'] : [], 'is_array'),
            );

            return [
                'name' => (string) ($intent['name'] ?? ''),
                'desc' => (string) ($intent['desc'] ?? ''),
                'examples' => array_values($examples),
                'slots' => array_values(array_filter(is_array($intent['slots'] ?? null) ? $intent['slots'] : [], 'is_array')),
                'answer' => (string) ($intent['answer'] ?? ''),
                ...(($intent['refuse'] ?? false) === true ? ['refuse' => true] : []),
            ];
        }, $stored));
    }

    /**
     * @param  list<array{name: string, examples: list<array{text: string, trained: bool}>, slots: list<array{name: string, entity: string}>, answer: string, refuse?: true}>  $intents
     * @param  list<array{id: string}>  $entities
     * @return list<string>
     */
    public static function intentErrors(array $intents, array $entities): array
    {
        $errors = [];
        $names = [];
        $owners = [];
        $known = [...self::SYSTEM_ENTITIES, ...array_column($entities, 'id')];
        foreach ($intents as $intent) {
            $name = $intent['name'];
            if ($name === '' || mb_strlen($name) > 40) {
                $errors[] = '인텐트 이름은 1~40자로 넣어 주세요.';

                continue;
            }
            if (isset($names[$name])) {
                $errors[] = "인텐트 이름이 겹칩니다: {$name}";
            }
            $names[$name] = true;
            foreach ($intent['examples'] as $example) {
                $text = $example['text'];
                if (mb_strlen($text) > 200) {
                    $errors[] = "「{$name}」: 예시 문장은 200자까지 넣을 수 있습니다.";
                }
                if (isset($owners[$text]) && $owners[$text] !== $name) {
                    $errors[] = "예시 「{$text}」: 「{$owners[$text]}」 · 「{$name}」 두 인텐트에 함께 들어 있습니다. 한 곳에만 두세요.";
                }
                $owners[$text] = $name;
            }
            foreach ($intent['slots'] as $slot) {
                if (! preg_match(self::VARIABLE_NAME, $slot['name'])) {
                    $errors[] = "「{$name}」의 슬롯 이름 「{$slot['name']}」: 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄만 쓸 수 있습니다.";
                }
                if (! in_array($slot['entity'], $known, true)) {
                    $errors[] = "「{$name}」의 슬롯 「{$slot['name']}」: 없는 엔터티({$slot['entity']})를 가리킵니다.";
                }
            }
            if (isset($intent['refuse']) && trim($intent['answer']) === '') {
                $errors[] = "「{$name}」: 거절로 표시한 인텐트에는 간편 답변(거절할 때 할 말)을 넣어 주세요.";
            }
            if (mb_strlen($intent['answer']) > 500) {
                $errors[] = "「{$name}」: 간편 답변은 500자까지 넣을 수 있습니다.";
            }
        }

        return $errors;
    }

    /**
     * 학습 — 지금 있는 예시 문장을 모두 추론에 쓰도록 표시한다.
     *
     * @param  list<mixed>  $stored
     * @return list<array<string, mixed>>
     */
    public static function train(array $stored): array
    {
        return array_map(fn (array $intent): array => [
            ...$intent,
            'examples' => array_map(fn (array $example): array => ['text' => $example['text'], 'trained' => true], $intent['examples']),
        ], self::fromStored($stored));
    }

    /**
     * 챗봇 페이지에 내보낼 인텐트 — 학습된 예시만 남긴다.
     *
     * @param  list<mixed>  $stored
     * @return list<array{name: string, examples: list<array{text: string, trained: bool}>, slots: list<array<string, mixed>>, answer: string, refuse?: true}>
     */
    public static function forChat(array $stored): array
    {
        return array_map(fn (array $intent): array => [
            'name' => $intent['name'],
            'examples' => array_values(array_filter($intent['examples'], fn (array $example): bool => $example['trained'])),
            'slots' => $intent['slots'],
            'answer' => $intent['answer'],
            ...(isset($intent['refuse']) ? ['refuse' => true] : []),
        ], self::fromStored($stored));
    }

    /** @return list<string> */
    private static function patternErrors(string $label, string $pattern): array
    {
        if ($pattern === '' || mb_strlen($pattern) > 200) {
            return ["{$label}: 정규식을 1~200자로 넣어 주세요."];
        }

        return self::compiles($pattern) ? [] : ["{$label}: 정규식을 읽을 수 없습니다."];
    }

    /** 정규식을 읽을 수 있는가. 읽지 못할 때 PHP 가 내는 경고는 삼킨다(결과만 본다). */
    private static function compiles(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match('/'.str_replace('/', '\/', $pattern).'/u', '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  list<array{value: string, synonyms: list<string>}>  $values
     * @return list<string>
     */
    private static function valueErrors(string $label, array $values): array
    {
        if ($values === []) {
            return ["{$label}: 값을 하나 이상 넣어 주세요."];
        }
        $errors = [];
        $owners = [];
        $seen = [];
        foreach ($values as $row) {
            if ($row['value'] === '' || mb_strlen($row['value']) > 40) {
                $errors[] = "{$label}: 대표값은 1~40자로 넣어 주세요.";

                continue;
            }
            if (isset($seen[$row['value']])) {
                $errors[] = "{$label}: 대표값 「{$row['value']}」 — 두 번 들어 있습니다.";
            }
            $seen[$row['value']] = true;
            foreach ([$row['value'], ...$row['synonyms']] as $word) {
                if (isset($owners[$word]) && $owners[$word] !== $row['value']) {
                    $errors[] = "{$label}: 「{$word}」 — 「{$owners[$word]}」 · 「{$row['value']}」 두 값에 함께 들어 있습니다.";
                }
                $owners[$word] = $row['value'];
            }
        }

        return $errors;
    }
}
