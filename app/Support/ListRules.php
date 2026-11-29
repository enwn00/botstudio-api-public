<?php

namespace App\Support;

/**
 * 목록 노드 설정의 저장 규칙 — 대화 실행 서비스 · 관리자 화면의 list.ts(listCfgErrors · templateErrors · cssErrors)와 같은 상한 · 거부 규칙.
 * 틀(html)이 없는 옛 설정(source · title · columns · saveTo)은 보지 않는다(지금까지의 규칙 그대로).
 * 틀 · CSS 를 실제로 정리하는 것은 대화 실행 서비스가 그릴 때 한다 — 여기서는 저장을 막아 관리자에게 알린다.
 */
class ListRules
{
    public const LIMITS = [
        'fields' => 10, 'rows' => 20, 'items' => 20, 'maps' => 10, 'codes' => 100, 'code' => 50, 'label' => 100, 'suffix' => 10, 'fieldLabel' => 40,
        'text' => 500, 'html' => 4000, 'css' => 8000, 'value' => 200, 'url' => 1000, 'map' => 10, 'cfgBytes' => 60 * 1024,
    ];

    public const LAYOUTS = ['vertical', 'carousel', 'grid'];

    private const DROP_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math', 'template', 'noscript', 'link', 'meta', 'base', 'video', 'audio', 'canvas', 'frame', 'frameset'];

    private const FIELD_KEY = '/^[a-z][a-z0-9_]{0,29}$/';

    private const VAR_KEY = '/^[a-z][a-z0-9_]{0,40}$/';

    private const AS_KEY = '/^[a-z][a-z0-9_]{0,19}$/';

    private const NUMBER = '/^[+-]?\d+(\.\d+)?$/';

    /** http(s) 절대 주소 — 메시지 링크 · 목록 링크 · 이미지와 같은 규칙(list.ts 의 safeLink) */
    public static function safeLink(string $url): bool
    {
        return mb_strlen($url) <= self::LIMITS['url'] && preg_match('/^https?:\/\/[^\s"\'<>\\\\`]+$/iu', $url) === 1;
    }

    /**
     * 목록 노드 설정의 오류(노드 이름 $title 을 앞에 붙인 문장). 옛 설정이면 빈 배열.
     *
     * @return list<string>
     */
    public static function errors(mixed $cfg, string $title): array
    {
        $c = is_object($cfg) || is_array($cfg) ? json_decode((string) json_encode($cfg), true) : [];
        if (! is_array($c) || ! is_string($c['html'] ?? null)) {
            return [];
        }
        $T = $title;
        $L = self::LIMITS;
        $out = [];
        $fields = is_array($c['fields'] ?? null) ? array_values($c['fields']) : [];
        $keys = array_map(fn (mixed $f): string => self::str(is_array($f) ? ($f['key'] ?? '') : ''), $fields);
        $from = $c['from'] ?? null;
        if ($from !== null && $from !== 'var' && $from !== 'manual') {
            $out[] = "{$T}: 목록 데이터는 「변수」 · 「직접 입력」 중 하나여야 합니다";
        }
        if (count($fields) > $L['fields']) {
            $out[] = "{$T}: 항목 값은 {$L['fields']}개까지입니다";
        }
        if ($from === 'manual' && $fields === []) {
            $out[] = "{$T}: 직접 입력에는 항목 값(필드 틀)이 하나 이상 있어야 합니다";
        }
        foreach ($fields as $i => $f) {
            $f = is_array($f) ? $f : [];
            $key = $keys[$i];
            if (preg_match(self::FIELD_KEY, $key) !== 1) {
                $out[] = "{$T}: 항목 값 이름 「{$key}」는 영문 소문자로 시작하고 영문 소문자 · 숫자 · 밑줄 30자까지입니다";
            } elseif (str_starts_with($key, 'sys_') || str_ends_with($key, '_label')) {
                $out[] = "{$T}: 항목 값 이름 「{$key}」는 쓸 수 없습니다(sys_ 로 시작하거나 _label 로 끝나는 이름은 예약)";
            }
            if (array_search($key, $keys, true) !== $i) {
                $out[] = "{$T}: 항목 값 이름 「{$key}」가 겹칩니다";
            }
            if (mb_strlen(self::str($f['label'] ?? '')) > $L['fieldLabel']) {
                $out[] = "{$T}: 항목 값 「{$key}」의 보이는 이름은 {$L['fieldLabel']}자까지입니다";
            }
            if (array_key_exists('type', $f) && ! in_array($f['type'], ['text', 'number', 'image', 'link'], true)) {
                $out[] = "{$T}: 항목 값 「{$key}」의 유형이 맞지 않습니다";
            }
        }
        if ($from === 'manual') {
            $rows = is_array($c['rows'] ?? null) ? array_values($c['rows']) : [];
            if (count($rows) < 1 || count($rows) > $L['rows']) {
                $out[] = "{$T}: 직접 입력 항목은 1~{$L['rows']}개여야 합니다";
            }
            foreach ($rows as $n => $row) {
                $row = is_array($row) ? $row : [];
                $number = $n + 1;
                if (array_filter($keys, fn (string $k): bool => trim(self::str($row[$k] ?? '')) !== '') === []) {
                    $out[] = "{$T}: {$number}번째 항목에 값이 하나도 없습니다";
                }
                foreach ($fields as $i => $f) {
                    $value = self::str($row[$keys[$i]] ?? '');
                    if ($value === '') {
                        continue;
                    }
                    $type = is_array($f) ? ($f['type'] ?? null) : null;
                    if ($type === 'number' && preg_match(self::NUMBER, trim($value)) !== 1) {
                        $out[] = "{$T}: {$number}번째 항목의 「{$keys[$i]}」는 숫자여야 합니다(쉼표 없이)";
                    } elseif (($type === 'image' || $type === 'link') && ! self::safeLink($value)) {
                        $out[] = "{$T}: {$number}번째 항목의 「{$keys[$i]}」는 http(s) 주소여야 합니다(공백 · 따옴표 없이 ".number_format($L['url']).'자까지)';
                    } elseif ($type !== 'image' && $type !== 'link' && mb_strlen($value) > $L['value']) {
                        $out[] = "{$T}: {$number}번째 항목의 「{$keys[$i]}」는 {$L['value']}자까지입니다";
                    }
                }
            }
        }
        if (array_key_exists('layout', $c) && ! in_array($c['layout'], self::LAYOUTS, true)) {
            $out[] = "{$T}: 표시 방식이 맞지 않습니다";
        }
        if (array_key_exists('cols', $c) && ! (is_int($c['cols']) && $c['cols'] >= 2 && $c['cols'] <= 4)) {
            $out[] = "{$T}: 바둑판 한 줄 칸 수는 2~4 입니다";
        }
        if (array_key_exists('max', $c) && ! (is_int($c['max']) && $c['max'] >= 0 && $c['max'] <= $L['items'])) {
            $out[] = "{$T}: 보여 줄 개수는 0(전부) 또는 1~{$L['items']} 입니다";
        }
        foreach (['title' => '목록 위 안내 문구', 'emptyText' => '목록이 비었을 때 문구', 'failText' => '불러오지 못했을 때 문구'] as $k => $name) {
            if (mb_strlen(self::str($c[$k] ?? '')) > $L['text']) {
                $out[] = "{$T}: {$name}는 {$L['text']}자까지입니다";
            }
        }
        foreach (self::templateErrors($c['html']) as $error) {
            $out[] = "{$T}: {$error}";
        }
        foreach (self::cssErrors(self::str($c['css'] ?? '')) as $error) {
            $out[] = "{$T}: {$error}";
        }
        $maps = is_array($c['maps'] ?? null) ? array_values($c['maps']) : [];
        if (count($maps) > $L['maps']) {
            $out[] = "{$T}: 코드 값 바꾸기는 {$L['maps']}개까지입니다";
        }
        $mapFields = array_map(fn (mixed $m): string => self::str(is_array($m) ? ($m['field'] ?? '') : ''), $maps);
        foreach ($maps as $i => $m) {
            $m = is_array($m) ? $m : [];
            $field = $mapFields[$i];
            if ($keys !== [] && ! in_array($field, $keys, true)) {
                $out[] = "{$T}: 코드 값 바꾸기의 항목 값 「{$field}」가 항목 값에 없습니다";
            }
            if (array_search($field, $mapFields, true) !== $i) {
                $out[] = "{$T}: 코드 값 바꾸기에 「{$field}」를 두 번 골랐습니다";
            }
            if (array_key_exists('how', $m) && $m['how'] !== 'table' && $m['how'] !== 'amount') {
                $out[] = "{$T}: 코드 값 바꾸기의 방법이 맞지 않습니다";
            }
            $codes = is_array($m['codes'] ?? null) ? array_values($m['codes']) : [];
            if (count($codes) > $L['codes']) {
                $out[] = "{$T}: 「{$field}」의 코드는 {$L['codes']}개까지입니다";
            }
            $seen = [];
            foreach ($codes as $x) {
                $code = trim(self::str(is_array($x) ? ($x['code'] ?? '') : ''));
                $label = self::str(is_array($x) ? ($x['label'] ?? '') : '');
                if ($code === '') {
                    $out[] = "{$T}: 「{$field}」에 빈 코드 줄이 있습니다";
                } elseif (isset($seen[$code])) {
                    $out[] = "{$T}: 「{$field}」에 코드 「{$code}」가 두 번 있습니다";
                }
                $seen[$code] = true;
                if (mb_strlen($code) > $L['code'] || mb_strlen($label) > $L['label']) {
                    $out[] = "{$T}: 「{$field}」의 코드는 {$L['code']}자 · 글자는 {$L['label']}자까지입니다";
                }
            }
            if (mb_strlen(self::str($m['emptyLabel'] ?? '')) > $L['label']) {
                $out[] = "{$T}: 「{$field}」의 값이 없을 때 글자는 {$L['label']}자까지입니다";
            }
            if (mb_strlen(self::str($m['suffix'] ?? '')) > $L['suffix']) {
                $out[] = "{$T}: 「{$field}」의 뒤에 붙일 글자는 {$L['suffix']}자까지입니다";
            }
        }
        $pick = $c['pick'] ?? null;
        if ($pick !== null && ! in_array($pick, ['next', 'none', 'link'], true)) {
            $out[] = "{$T}: 누르면 할 일이 맞지 않습니다";
        }
        if ($pick === 'link' && ! in_array(self::str($c['linkField'] ?? ''), $keys, true)) {
            $out[] = "{$T}: 링크 열기에 쓸 항목 값(링크)을 고르세요";
        }
        $saveTo = self::str($c['saveTo'] ?? '');
        if ($saveTo !== '' && preg_match(self::VAR_KEY, $saveTo) !== 1) {
            $out[] = "{$T}: 고른 번호를 넣을 변수 이름은 영문 소문자로 시작해야 합니다";
        }
        $as = self::str($c['as'] ?? '');
        if ($as !== '' && preg_match(self::AS_KEY, $as) !== 1) {
            $out[] = "{$T}: 누른 값 변수의 접두어는 영문 소문자로 시작하고 20자까지입니다";
        }
        $map = is_array($c['map'] ?? null) ? array_values($c['map']) : [];
        if (count($map) > $L['map']) {
            $out[] = "{$T}: 값 → 변수 매핑은 {$L['map']}줄까지입니다";
        }
        $labels = array_map(fn (string $f): string => $f.'_label', $mapFields);
        foreach ($map as $m) {
            $field = self::str(is_array($m) ? ($m['field'] ?? '') : '');
            $to = self::str(is_array($m) ? ($m['to'] ?? '') : '');
            if (preg_match(self::VAR_KEY, $to) !== 1) {
                $out[] = "{$T}: 매핑의 변수 이름 「{$to}」는 영문 소문자로 시작해야 합니다";
            }
            if ($keys !== [] && ! in_array($field, $keys, true) && ! in_array($field, $labels, true) && $field !== 'no') {
                $out[] = "{$T}: 매핑의 항목 값 「{$field}」가 없습니다";
            }
        }
        $echo = self::str($c['echoField'] ?? '');
        if ($echo !== '' && $keys !== [] && ! in_array($echo, $keys, true) && ! in_array($echo, $labels, true)) {
            $out[] = "{$T}: 말풍선에 쓸 항목 값 「{$echo}」가 없습니다";
        }
        if (strlen((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $L['cfgBytes']) {
            $out[] = "{$T}: 목록 설정이 ".($L['cfgBytes'] / 1024).'KB 를 넘습니다';
        }

        return array_values(array_unique($out));
    }

    /**
     * 항목 틀(HTML)의 오류.
     *
     * @return list<string>
     */
    public static function templateErrors(string $html): array
    {
        $out = [];
        if (mb_strlen($html) > self::LIMITS['html']) {
            $out[] = '항목 HTML 은 '.number_format(self::LIMITS['html']).'자까지 쓸 수 있습니다';
        }
        if (preg_match('/<\s*\/?\s*('.implode('|', self::DROP_TAGS).')\b/iu', $html, $tag) === 1) {
            $out[] = '항목 HTML 에 <'.strtolower($tag[1]).'> 태그는 쓸 수 없습니다';
        }
        if (preg_match('/<[^>]*\son[a-z]+\s*=/iu', $html) === 1) {
            $out[] = '항목 HTML 에 on… 이벤트 속성은 쓸 수 없습니다';
        }
        if (preg_match('/<[^>]*\sstyle\s*=/iu', $html) === 1) {
            $out[] = '항목 HTML 에 style 속성은 쓸 수 없습니다 — 모양은 CSS 칸에 적어 주세요';
        }
        if (preg_match('/(java|vb)script\s*:/iu', $html) === 1) {
            $out[] = '항목 HTML 에 javascript: 주소는 쓸 수 없습니다';
        }
        if (preg_match('/<\s*\/?\s*\{/u', $html) === 1 || preg_match('/<[^>]*\s[^\s=>"\']*\{[^}]*\}[^\s=>"\']*\s*=/u', $html) === 1) {
            $out[] = '{자리}는 태그 이름 · 속성 이름에 쓸 수 없습니다';
        }
        preg_match_all('/<[^>]*?\s([a-z][a-z0-9-]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', $html, $attrs, PREG_SET_ORDER);
        foreach ($attrs as $attr) {
            if (preg_match('/\{[^}]*\}/u', $attr[2]) === 1 && ! in_array(strtolower($attr[1]), ['class', 'src', 'alt'], true)) {
                $out[] = '{자리}는 글자 자리와 src · alt · class 값 안에서만 쓸 수 있습니다';
                break;
            }
        }

        return $out;
    }

    /** 주석을 걷어 낸다. 닫히지 않은 주석이면 null */
    public static function stripComments(string $css): ?string
    {
        $out = '';
        $i = 0;
        while ($i < strlen($css)) {
            $open = strpos($css, '/*', $i);
            if ($open === false) {
                $out .= substr($css, $i);
                break;
            }
            $close = strpos($css, '*/', $open + 2);
            if ($close === false) {
                return null;
            }
            $out .= substr($css, $i, $open - $i).' ';
            $i = $close + 2;
        }

        return $out;
    }

    /**
     * 관리자 CSS 의 오류 — 주석을 걷어 낸 뒤 본다. 대소문자 · 공백 · 줄바꿈 변형도 막는다.
     *
     * @return list<string>
     */
    public static function cssErrors(string $css, string $box = 'lst'): array
    {
        $out = [];
        if (mb_strlen($css) > self::LIMITS['css']) {
            $out[] = 'CSS 는 '.number_format(self::LIMITS['css']).'자까지 쓸 수 있습니다';
        }
        $text = self::stripComments($css);
        if ($text === null) {
            return [...$out, 'CSS 에 닫히지 않은 주석(/* …)이 있습니다'];
        }
        if (preg_match('/[<\\\\]/u', $text) === 1) {
            $out[] = 'CSS 에 < 와 역슬래시(\\)는 쓸 수 없습니다';
        }
        if (preg_match('/expression\s*\(|(java|vb)script\s*:|behavior\s*:|-moz-binding/iu', $text) === 1) {
            $out[] = 'CSS 에 expression · javascript: · behavior · -moz-binding 은 쓸 수 없습니다';
        }
        if (preg_match('/(?:-webkit-)?image-set\s*\(|cross-fade\s*\(|\belement\s*\(|\bimage\s*\(|\bsrc\s*\(|\bpaint\s*\(/iu', $text) === 1) {
            $out[] = 'CSS 에서 바깥 자원을 부르는 함수(image-set · cross-fade · element · image · src · paint)는 쓸 수 없습니다 — 이미지는 url(https://…) 로';
        }
        if (preg_match('/@(import|font-face|charset|namespace|page|layer|property|container|keyframes|counter-style|font-feature-values|scope|starting-style)\b/iu', $text) === 1) {
            $out[] = 'CSS 에는 @media · @supports 밖의 @규칙을 쓸 수 없습니다';
        }
        preg_match_all('/url\s*\(/iu', $text, $urls, PREG_OFFSET_CAPTURE);
        foreach ($urls[0] as [$match, $offset]) {
            $start = $offset + strlen($match);
            $close = strpos($text, ')', $start);
            $arg = $close === false ? '' : trim(substr($text, $start, $close - $start));
            $arg = trim((string) preg_replace('/^([\'"])(.*)\1$/s', '$2', $arg));
            if (preg_match('/^https:\/\/[^\s"\'()<>]+$/iu', $arg) !== 1 || mb_strlen($arg) > self::LIMITS['url']) {
                $out[] = 'CSS 의 url() 에는 https:// 주소만 넣을 수 있습니다';
                break;
            }
        }
        if ($out !== []) {
            return $out;
        }
        $blocks = self::parseCss($text);
        if (is_string($blocks)) {
            return [$blocks];
        }
        foreach (self::selectors($blocks) as $selector) {
            $error = self::selectorError($selector, $box);
            if ($error !== null) {
                $out[] = $error;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 주석을 걷어 낸 CSS 를 덩어리로 읽는다. 모양이 틀리면 그 까닭.
     *
     * @return list<array{kind: string, selectors?: list<string>, rules?: list<array<string, mixed>>}>|string
     */
    private static function parseCss(string $css, int $depth = 0): array|string
    {
        $blocks = [];
        $i = 0;
        $length = strlen($css);
        while ($i < $length) {
            $open = strpos($css, '{', $i);
            $rest = $open === false ? substr($css, $i) : substr($css, $i, $open - $i);
            if ($open === false) {
                if (trim($rest) !== '') {
                    return 'CSS 끝에 덩어리({ … })가 아닌 글이 남아 있습니다';
                }
                break;
            }
            if (str_contains($rest, '}')) {
                return '여는 { 없이 닫는 } 가 있습니다';
            }
            if (str_contains($rest, ';')) {
                return '덩어리 밖에 ; 로 끝나는 문장이 있습니다';
            }
            $prelude = trim($rest);
            $level = 1;
            $j = $open + 1;
            for (; $j < $length && $level > 0; $j++) {
                if ($css[$j] === '{') {
                    $level++;
                } elseif ($css[$j] === '}') {
                    $level--;
                }
            }
            if ($level !== 0) {
                return '{ 와 } 의 짝이 맞지 않습니다';
            }
            $inner = substr($css, $open + 1, $j - 1 - ($open + 1));
            if ($prelude === '') {
                return '선택자가 없는 덩어리가 있습니다';
            }
            if (str_starts_with($prelude, '@')) {
                $name = preg_match('/^@([a-z-]+)/i', $prelude, $m) === 1 ? strtolower($m[1]) : '';
                if ($name !== 'media' && $name !== 'supports') {
                    return "@{$name} 는 쓸 수 없습니다(@media · @supports 만)";
                }
                if ($depth > 0) {
                    return '@media · @supports 는 겹쳐 쓸 수 없습니다';
                }
                $rules = self::parseCss($inner, $depth + 1);
                if (is_string($rules)) {
                    return $rules;
                }
                $blocks[] = ['kind' => 'group', 'rules' => $rules];
            } else {
                if (str_contains($inner, '{') || str_contains($inner, '}')) {
                    return '덩어리 안에 다른 덩어리를 넣을 수 없습니다(CSS 중첩)';
                }
                $blocks[] = ['kind' => 'rule', 'selectors' => self::splitSelectors($prelude)];
            }
            $i = $j;
        }

        return $blocks;
    }

    /** @return list<string> */
    private static function splitSelectors(string $prelude): array
    {
        $out = [];
        $depth = 0;
        $current = '';
        foreach (mb_str_split($prelude) as $ch) {
            if ($ch === '(' || $ch === '[') {
                $depth++;
            }
            if ($ch === ')' || $ch === ']') {
                $depth--;
            }
            if ($ch === ',' && $depth === 0) {
                $out[] = trim($current);
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        $out[] = trim($current);

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string>
     */
    private static function selectors(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $out = [...$out, ...($block['kind'] === 'group' ? self::selectors($block['rules']) : $block['selectors'])];
        }

        return $out;
    }

    /** 상자 밖을 가리키는 선택자(+ · ~ 로 상자의 이웃, 앞에 붙은 결합자)는 받지 않는다. $box 는 'lst'(목록) · 'web'(웹 콘텐츠) */
    private static function selectorError(string $selector, string $box = 'lst'): ?string
    {
        if ($selector === '') {
            return '빈 선택자가 있습니다';
        }
        if (preg_match('/^[>+~]/', $selector) === 1) {
            return "선택자 「{$selector}」 앞에 결합자(> + ~)를 쓸 수 없습니다";
        }
        if (in_array(self::boxCombinator($selector, $box), ['+', '~'], true)) {
            return "선택자 「{$selector}」는 ".($box === 'lst' ? '목록' : '웹 콘텐츠').' 상자 밖(이웃)을 가리킵니다';
        }

        return null;
    }

    /**
     * 상자 선택자(.lst · .web 로 시작)에서 상자 자신을 가리키는 첫 덩어리가 끝난 뒤의 결합자. 괄호 · 대괄호의 깊이를 세어
     * :not(.a .b) · :is(.x, .y) 처럼 가짜 클래스 인자 안의 공백 · 결합자를 덩어리의 끝으로 보지 않는다(list.ts 의 boxCombinator 와 같다).
     */
    public static function boxCombinator(string $selector, string $box = 'lst'): ?string
    {
        if (preg_match('/^\.'.preg_quote($box, '/').'(?![A-Za-z0-9_-])/', $selector) !== 1) {
            return null;
        }
        $depth = 0;
        $length = strlen($selector);
        $i = strlen($box) + 1;
        for (; $i < $length; $i++) {
            $ch = $selector[$i];
            if ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && (ctype_space($ch) || $ch === '>' || $ch === '+' || $ch === '~')) {
                break;
            }
        }
        $rest = ltrim(substr($selector, $i));

        return $rest === '' ? null : $rest[0];
    }

    private static function str(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : '';
    }
}
