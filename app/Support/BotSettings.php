<?php

namespace App\Support;

/**
 * 챗봇 페이지에 보이는 설정(스킨 · 인트로)의 기본값과 합치기.
 * 저장된 값이 일부만 있어도 화면이 깨지지 않도록 항상 기본값 위에 덮어 돌려준다.
 */
class BotSettings
{
    /** 스킨에서 바꿀 수 있는 색 이름 — 모두 #RRGGBB 여야 한다 */
    public const COLOR_KEYS = ['brand', 'headerBg', 'headerFg', 'sheetBg', 'botBg', 'botFg', 'meBg', 'meFg'];

    public const MENU_ICONS = ['calendar', 'info', 'receipt', 'price', 'headset', 'clock', 'user', 'help'];

    /** 첫 화면 안내 카드의 글자 수 상한 — 제목 · 세 줄(대화 흐름 · 문서 질문 · 하던 입력으로 돌아오기) */
    public const GUIDE_LIMITS = ['title' => 30, 'flow' => 60, 'ask' => 60, 'resume' => 60];

    /** 첫 화면 안내 카드 기본 문구 — 챗봇 화면(chat firstrun.ts GUIDE_DEFAULTS)과 같다 */
    public const GUIDE_DEFAULTS = [
        'use' => true,
        'title' => '처음이라면 이렇게 해 보세요',
        'flow' => '단계별로 물어보며 신청까지 도와드려요.',
        'ask' => '등록된 안내 문서에서 찾아 근거와 함께 답해요.',
        'resume' => '입력 중에 궁금한 걸 물어보면, 답한 뒤 하던 입력으로 돌아와요.',
    ];

    /**
     * @return array{skin: array<string, mixed>, intro: array<string, mixed>}
     */
    public static function defaults(string $botName): array
    {
        return [
            'skin' => [
                'preset' => 'sky',
                'brand' => '#0A78C2',
                'headerBg' => '#BCD7E4',
                'headerFg' => '#2F4A5A',
                'sheetBg' => '#FFFFFF',
                'botBg' => '#F1F3F5',
                'botFg' => '#16191D',
                'meBg' => '#0A78C2',
                'meFg' => '#FFFFFF',
                'radius' => 12,
                'fontSize' => 'md',
                'avatar' => 'bot',
                'title' => $botName,
                'showTime' => true,
                'placeholder' => '궁금하신 내용을 입력해 주세요',
            ],
            'tools' => [],
            // 상담사 연결 문구(고칠목록 E-7) — 상담사 연결 노드의 안내 문구가 비어 있을 때 쓴다. 비면 실행 서비스의 일반 문구
            'handoff' => ['message' => ''],
            'intro' => [
                'use' => true,
                'greeting' => "안녕하세요.\n{$botName}\n상담 챗봇이에요.",
                'highlight' => $botName,
                'sub' => "궁금한 점을 편하게 물어보세요.\n제가 도와드릴게요.",
                'menus' => [],
                'guide' => self::GUIDE_DEFAULTS,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $saved
     * @return array{skin: array<string, mixed>, intro: array<string, mixed>, tools: list<array<string, mixed>>, handoff: array{message: string}}
     */
    public static function merged(string $botName, ?array $saved): array
    {
        $base = self::defaults($botName);
        $saved ??= [];

        $intro = array_merge($base['intro'], is_array($saved['intro'] ?? null) ? $saved['intro'] : []);
        // 안내 카드는 한 겹 더 합친다 — 일부 칸만 저장해도 나머지는 기본 문구
        $guide = is_array($saved['intro']['guide'] ?? null) ? array_intersect_key($saved['intro']['guide'], self::GUIDE_DEFAULTS) : [];
        $intro['guide'] = array_map(fn (mixed $v): mixed => is_string($v) ? trim($v) : $v, array_merge(self::GUIDE_DEFAULTS, $guide));

        return [
            'skin' => array_merge($base['skin'], is_array($saved['skin'] ?? null) ? $saved['skin'] : []),
            'intro' => $intro,
            'tools' => self::normalizeTools(is_array($saved['tools'] ?? null) ? $saved['tools'] : []),
            'handoff' => ['message' => is_string($saved['handoff']['message'] ?? null) ? trim($saved['handoff']['message']) : ''],
        ];
    }

    /**
     * 관리자가 보낸 설정을 검사한다. 문제가 있으면 사람이 읽을 문장을 돌려준다.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function errors(array $settings): array
    {
        $errors = [];
        $skin = $settings['skin'] ?? [];
        if (! is_array($skin)) {
            return ['스킨 설정의 모양이 맞지 않습니다.'];
        }
        foreach (self::COLOR_KEYS as $key) {
            if (isset($skin[$key]) && ! preg_match('/^#[0-9a-fA-F]{6}$/', (string) $skin[$key])) {
                $errors[] = "스킨 색 {$key} 는 #RRGGBB 로 넣어 주세요.";
            }
        }
        if (isset($skin['radius']) && (! is_numeric($skin['radius']) || $skin['radius'] < 0 || $skin['radius'] > 24)) {
            $errors[] = '말풍선 둥글기는 0~24 사이로 넣어 주세요.';
        }
        if (array_key_exists('resume', $skin)) {
            $errors = [...$errors, ...self::resumeErrors($skin['resume'])];
        }
        $intro = $settings['intro'] ?? [];
        if (! is_array($intro)) {
            return [...$errors, '인트로 설정의 모양이 맞지 않습니다.'];
        }
        $menus = $intro['menus'] ?? [];
        if (! is_array($menus) || count($menus) > 8) {
            $errors[] = '빠른 메뉴는 8개까지 넣을 수 있습니다.';
        } else {
            foreach ($menus as $index => $menu) {
                if (! is_array($menu) || trim((string) ($menu['label'] ?? '')) === '' || trim((string) ($menu['say'] ?? '')) === '') {
                    $errors[] = '빠른 메뉴 '.($index + 1).'번: 버튼 이름과 보낼 말을 모두 넣어 주세요.';
                }
            }
        }

        if (array_key_exists('guide', $intro)) {
            $errors = [...$errors, ...self::guideErrors($intro['guide'])];
        }

        if (array_key_exists('tools', $settings)) {
            $errors = [...$errors, ...self::toolErrors($settings['tools'])];
        }

        if (array_key_exists('handoff', $settings)) {
            $handoff = $settings['handoff'];
            if (! is_array($handoff) || (array_key_exists('message', $handoff) && ! is_string($handoff['message']))) {
                $errors[] = '상담사 연결 문구 설정의 모양이 맞지 않습니다.';
            } elseif (mb_strlen(trim((string) ($handoff['message'] ?? ''))) > 300) {
                $errors[] = '상담사 연결 문구는 300자까지 넣을 수 있습니다.';
            }
        }

        return $errors;
    }

    /** 대화 이어 보기 시간 N 의 범위와 기본값(CH-1 · ADM-SKN-11) — 실행 서비스의 resume-browser.ts 와 같다 */
    public const RESUME_HOURS_MIN = 1;

    public const RESUME_HOURS_MAX = 24;

    public const RESUME_HOURS_DEFAULT = 2;

    /**
     * 대화 이어 보기 범위 skin.resume = { scope: tab | browser, hours: 1~24 정수 }. 값이 없으면 「탭마다 새 대화」(실행 서비스가 tab 으로 본다)
     *
     * @return list<string>
     */
    public static function resumeErrors(mixed $resume): array
    {
        if (! is_array($resume) || ($resume !== [] && array_is_list($resume))) {
            return ['대화 이어 보기 설정의 모양이 맞지 않습니다.'];
        }
        $errors = [];
        if (! in_array($resume['scope'] ?? null, ['tab', 'browser'], true)) {
            $errors[] = '대화 이어 보기는 「탭마다 새 대화」 또는 「이 브라우저에서 이어 보기」로 넣어 주세요.';
        }
        if (array_key_exists('hours', $resume) && (! is_int($resume['hours']) || $resume['hours'] < self::RESUME_HOURS_MIN || $resume['hours'] > self::RESUME_HOURS_MAX)) {
            $errors[] = '이어 보기 시간은 '.self::RESUME_HOURS_MIN.'~'.self::RESUME_HOURS_MAX.' 사이의 정수로 넣어 주세요.';
        }

        return $errors;
    }

    /**
     * 검사를 통과한 이어 보기 설정을 저장할 모양으로 — scope · hours 두 칸만, hours 가 없으면 기본 2
     *
     * @param  array<string, mixed>  $resume
     * @return array{scope: string, hours: int}
     */
    public static function normalizeResume(array $resume): array
    {
        return ['scope' => (string) $resume['scope'], 'hours' => (int) ($resume['hours'] ?? self::RESUME_HOURS_DEFAULT)];
    }

    /**
     * 첫 화면 안내 카드 — use 는 참 · 거짓, 나머지는 글자(비우면 화면에서 그 줄을 숨김)
     *
     * @return list<string>
     */
    public static function guideErrors(mixed $guide): array
    {
        if (! is_array($guide) || ($guide !== [] && array_is_list($guide))) {
            return ['안내 카드 설정의 모양이 맞지 않습니다.'];
        }
        $errors = [];
        if (array_key_exists('use', $guide) && ! is_bool($guide['use'])) {
            $errors[] = '안내 카드 사용 여부는 켜기 · 끄기로 넣어 주세요.';
        }
        $names = ['title' => '제목', 'flow' => '첫째 줄(메뉴로 시작하기)', 'ask' => '둘째 줄(그냥 물어보기)', 'resume' => '셋째 줄(입력하다가 딴 질문하기)'];
        foreach (self::GUIDE_LIMITS as $key => $max) {
            if (! array_key_exists($key, $guide)) {
                continue;
            }
            if (! is_string($guide[$key])) {
                $errors[] = "안내 카드 {$names[$key]}은 글자로 넣어 주세요.";
            } elseif (mb_strlen(trim($guide[$key])) > $max) {
                $errors[] = "안내 카드 {$names[$key]}은 {$max}자까지 넣을 수 있습니다.";
            }
        }

        return $errors;
    }

    /** 관리자가 등록하는 API 도구의 아이디 · 변수 이름 모양 */
    private const TOOL_ID = '/^[a-z][a-z0-9_]{1,39}$/';

    private const VAR_KEY = '/^[a-z][a-z0-9_]{0,39}$/';

    /** 예시 도구(GraphValidator::PARTS)와 겹치면 안 되는 아이디 */
    private const RESERVED_TOOL_IDS = ['member_find', 'reservation_list', 'reservation_change', 'reservation_create'];

    /**
     * 등록 API 도구를 저장할 모양으로(공백 정리 · 방식 대문자 · 없는 칸 채우기).
     *
     * @param  array<int, mixed>  $tools
     * @return list<array<string, mixed>>
     */
    public static function normalizeTools(array $tools): array
    {
        $out = [];
        foreach (array_values($tools) as $tool) {
            if (! is_array($tool)) {
                continue;
            }
            $method = strtoupper(trim((string) ($tool['method'] ?? 'GET')));
            $out[] = [
                'id' => trim((string) ($tool['id'] ?? '')),
                'name' => trim((string) ($tool['name'] ?? '')),
                'desc' => trim((string) ($tool['desc'] ?? '')),
                'method' => in_array($method, ['GET', 'POST'], true) ? $method : 'GET',
                'url' => trim((string) ($tool['url'] ?? '')),
                'body' => (string) ($tool['body'] ?? ''),
                'inputs' => array_values(array_map(fn (mixed $i): array => [
                    'label' => trim((string) (is_array($i) ? ($i['label'] ?? '') : '')),
                    'req' => (bool) (is_array($i) ? ($i['req'] ?? false) : false),
                ], is_array($tool['inputs'] ?? null) ? $tool['inputs'] : [])),
                'outputs' => array_values(array_map(function (mixed $o): array {
                    $o = is_array($o) ? $o : [];
                    $type = in_array($o['type'] ?? '', ['text', 'number', 'list'], true) ? $o['type'] : 'text';
                    $row = ['key' => trim((string) ($o['key'] ?? '')), 'label' => trim((string) ($o['label'] ?? '')), 'type' => $type, 'path' => trim((string) ($o['path'] ?? ''))];
                    if ($type === 'list') {
                        $row['idPath'] = trim((string) ($o['idPath'] ?? '')) ?: 'id';
                        $row['columns'] = array_values(array_map(fn (mixed $c): array => [
                            'key' => trim((string) (is_array($c) ? ($c['key'] ?? '') : '')),
                            'label' => trim((string) (is_array($c) ? ($c['label'] ?? '') : '')),
                        ], is_array($o['columns'] ?? null) ? $o['columns'] : []));
                    }

                    return $row;
                }, is_array($tool['outputs'] ?? null) ? $tool['outputs'] : [])),
                // 고객이 적은 값을 그대로 보낸다(입력 폼의 제출 시 검증 · API 선택지 · 주소 찾기) — 켠 도구에만 둔다(끄면 가려 보낸다)
                ...(($tool['raw'] ?? false) === true ? ['raw' => true] : []),
                // 요청 헤더(API 키 같은 비밀) — 저장된 것은 잠근 값(secret)만, 관리자가 새로 넣은 값(value)은 저장 전에 잠근다(sealToolHeaders)
                ...(($headers = self::normalizeHeaders($tool['headers'] ?? null)) !== [] ? ['headers' => $headers] : []),
            ];
        }

        return $out;
    }

    /** 도구 하나에 둘 수 있는 요청 헤더 수 · 값 길이 */
    public const TOOL_HEADER_LIMITS = ['count' => 5, 'value' => 1000];

    /** 정할 수 없는 헤더 — 연결 · 길이 · 호스트는 실행 서비스가 정한다 */
    private const RESERVED_HEADERS = ['host', 'content-length', 'content-type', 'connection', 'transfer-encoding', 'keep-alive', 'upgrade', 'te', 'trailer', 'expect', 'proxy-authorization', 'proxy-connection', 'user-agent', 'accept-encoding'];

    /**
     * @return list<array{name: string, secret: string, value?: string}>
     */
    private static function normalizeHeaders(mixed $headers): array
    {
        if (! is_array($headers)) {
            return [];
        }
        $out = [];
        foreach (array_values($headers) as $h) {
            if (! is_array($h)) {
                continue;
            }
            $row = ['name' => trim((string) ($h['name'] ?? '')), 'secret' => is_string($h['secret'] ?? null) ? $h['secret'] : ''];
            if (is_string($h['value'] ?? null) && $h['value'] !== '') {
                $row['value'] = $h['value'];
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 저장하기 전에 헤더 값을 잠근다 — 새로 넣은 값(value)은 잠그고, 비워 보낸 헤더는 같은 도구 · 같은 이름의 저장된 잠근 값을 이어 쓴다.
     * 관리자가 보낸 secret 은 쓰지 않는다(다른 봇의 잠근 값을 옮겨 오지 못하게). 이어 쓸 값도 없는 헤더는 문장으로 돌려준다
     *
     * @param  list<array<string, mixed>>  $tools  normalizeTools 를 거친 새 도구
     * @param  list<array<string, mixed>>  $saved  지금 저장된 도구
     * @return array{tools: list<array<string, mixed>>, errors: list<string>}
     */
    public static function sealToolHeaders(array $tools, array $saved): array
    {
        $old = [];
        foreach (self::normalizeTools($saved) as $t) {
            foreach ($t['headers'] ?? [] as $h) {
                $old[$t['id']][strtolower($h['name'])] = $h['secret'];
            }
        }
        $errors = [];
        foreach ($tools as $n => $tool) {
            if (! isset($tool['headers'])) {
                continue;
            }
            foreach ($tool['headers'] as $i => $h) {
                $value = $h['value'] ?? '';
                $secret = $value !== '' ? ToolSecret::seal($value) : ($old[$tool['id']][strtolower($h['name'])] ?? '');
                if ($secret === '') {
                    $errors[] = 'API 도구 '.($n + 1).'번'.($tool['name'] !== '' ? "(「{$tool['name']}」)" : '')."의 헤더 「{$h['name']}」에 값을 넣어 주세요.";
                }
                $tools[$n]['headers'][$i] = ['name' => $h['name'], 'secret' => $secret];
            }
        }

        return ['tools' => $tools, 'errors' => $errors];
    }

    /**
     * 관리자 화면에 보낼 도구 — 헤더는 이름과 「값 있음」만(잠근 값도 보내지 않는다)
     *
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    public static function toolsForAdmin(array $tools): array
    {
        return array_map(function (array $t): array {
            if (isset($t['headers'])) {
                $t['headers'] = array_map(fn (array $h): array => ['name' => $h['name'], 'set' => ($h['secret'] ?? '') !== ''], $t['headers']);
            }

            return $t;
        }, $tools);
    }

    /**
     * 요청 헤더의 모양 — 개수 · 이름(영문 · 숫자 · 하이픈, 정할 수 없는 이름 제외) · 겹침 · 값 길이 · 줄바꿈
     *
     * @param  list<array{name: string, secret: string, value?: string}>  $headers
     * @return list<string>
     */
    private static function hesample-fashions(string $at, array $headers): array
    {
        $errors = [];
        if (count($headers) > self::TOOL_HEADER_LIMITS['count']) {
            $errors[] = "{$at}: 요청 헤더는 ".self::TOOL_HEADER_LIMITS['count'].'개까지 넣을 수 있습니다.';
        }
        $seen = [];
        foreach ($headers as $h) {
            $name = strtolower($h['name']);
            if (! preg_match('/^[A-Za-z0-9-]{1,40}$/', $h['name']) || in_array($name, self::RESERVED_HEADERS, true) || str_starts_with($name, 'sec-') || str_starts_with($name, 'proxy-')) {
                $errors[] = "{$at}: 헤더 이름 「{$h['name']}」은 영문 · 숫자 · 하이픈 40자까지로 넣어 주세요(Host · Content-Type 같은 이름은 정할 수 없음).";
            } elseif (isset($seen[$name])) {
                $errors[] = "{$at}: 헤더 이름 「{$h['name']}」이 겹칩니다.";
            }
            $seen[$name] = true;
            $value = $h['value'] ?? '';
            if (mb_strlen($value) > self::TOOL_HEADER_LIMITS['value'] || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $errors[] = "{$at}: 헤더 「{$h['name']}」의 값은 줄바꿈 없이 ".self::TOOL_HEADER_LIMITS['value'].'자까지 넣어 주세요.';
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    public static function toolErrors(mixed $tools): array
    {
        if (! is_array($tools)) {
            return ['API 도구 목록의 모양이 맞지 않습니다.'];
        }
        if (count($tools) > 20) {
            return ['API 도구는 20개까지 등록할 수 있습니다.'];
        }
        $errors = [];
        $ids = [];
        foreach (self::normalizeTools($tools) as $n => $tool) {
            $at = 'API 도구 '.($n + 1).'번'.($tool['name'] !== '' ? "(「{$tool['name']}」)" : '');
            if (! preg_match(self::TOOL_ID, $tool['id']) || in_array($tool['id'], self::RESERVED_TOOL_IDS, true)) {
                $errors[] = "{$at}: 아이디는 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄 2~40자로 넣어 주세요(예시 도구 아이디는 쓸 수 없음).";
            } elseif (isset($ids[$tool['id']])) {
                $errors[] = "{$at}: 아이디 「{$tool['id']}」가 겹칩니다.";
            }
            $ids[$tool['id']] = true;
            if ($tool['name'] === '' || mb_strlen($tool['name']) > 40) {
                $errors[] = "{$at}: 이름은 1~40자로 넣어 주세요.";
            }
            if (! preg_match('#^https?://[^\s]+$#', $tool['url']) || mb_strlen($tool['url']) > 500) {
                $errors[] = "{$at}: 주소는 http:// 또는 https:// 로 시작하는 500자 이하로 넣어 주세요.";
            }
            if ($tool['method'] === 'POST' && $tool['body'] !== '' && json_decode(preg_replace('/\{[^{}]+\}/', 'x', $tool['body']) ?? '') === null) {
                $errors[] = "{$at}: 본문은 JSON 으로 넣어 주세요({입력 이름} 자리는 문자열 안에).";
            }
            $labels = array_column($tool['inputs'], 'label');
            if (in_array('', $labels, true) || count($labels) !== count(array_unique($labels))) {
                $errors[] = "{$at}: 입력 이름은 비우거나 겹치게 둘 수 없습니다.";
            }
            preg_match_all('/\{([^{}]+)\}/', $tool['url'].' '.$tool['body'], $m);
            foreach (array_unique($m[1]) as $slot) {
                if (! in_array($slot, $labels, true)) {
                    $errors[] = "{$at}: 주소 · 본문의 {{$slot}} 에 맞는 입력이 없습니다.";
                }
            }
            if ($tool['outputs'] === []) {
                $errors[] = "{$at}: 출력을 하나 이상 넣어 주세요.";
            }
            $keys = array_column($tool['outputs'], 'key');
            foreach ($tool['outputs'] as $o) {
                if (! preg_match(self::VAR_KEY, $o['key']) || $o['label'] === '') {
                    $errors[] = "{$at}: 출력 변수는 영문 소문자로 시작하는 영문 소문자 · 숫자 · 밑줄로, 이름도 함께 넣어 주세요.";
                    break;
                }
                if ($o['type'] === 'list' && ($o['columns'] === [] || in_array('', array_column($o['columns'], 'key'), true) || in_array('', array_column($o['columns'], 'label'), true))) {
                    $errors[] = "{$at}: 목록 출력 「{$o['label']}」에 보여 줄 칸(항목 경로와 이름)을 하나 이상 넣어 주세요.";
                }
            }
            if (count($keys) !== count(array_unique($keys))) {
                $errors[] = "{$at}: 출력 변수 이름이 겹칩니다.";
            }
            $errors = [...$errors, ...self::hesample-fashions($at, $tool['headers'] ?? [])];
        }

        return $errors;
    }
}
