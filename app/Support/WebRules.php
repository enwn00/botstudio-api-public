<?php

namespace App\Support;

/**
 * 웹 콘텐츠 노드 설정의 저장 규칙 — 대화 실행 서비스 · 관리자 화면의 web.ts(webCfgErrors · webUrlError · selectorError)와 같은 상한 · 거부 규칙.
 * 페이지를 실제로 가져오고 정리하는 것은 대화 실행 서비스가 노드를 실행할 때 한다 — 여기서는 저장을 막아 관리자에게 알린다.
 */
class WebRules
{
    public const LIMITS = ['url' => 1000, 'html' => 20000, 'selector' => 200, 'title' => 100, 'desc' => 200, 'failText' => 200, 'css' => 8000, 'cfgBytes' => 60 * 1024];

    /** 지원하는 선택자 — 태그 · #id · .class · [속성] · [속성="값"] 을 붙여 쓴 덩어리를 공백(자손) · > (자식)으로 잇고, 쉼표로 여럿 */
    private const SELECTOR = '/^\s*[A-Za-z0-9_#.\-\[\]="\' >,]+\s*$/';

    /**
     * 주소에서 {변수}를 뺀 모양이 http(s) 절대 주소이고, 스킴 · 호스트(포트 포함)에는 {변수}가 없는가 — 고객이 말한 값이 가져올 사이트를 바꾸지 못하게
     */
    public static function urlError(string $url): ?string
    {
        $L = self::LIMITS;
        if ($url === '') {
            return '페이지 주소를 넣어 주세요';
        }
        if (mb_strlen($url) > $L['url']) {
            return '페이지 주소는 '.number_format($L['url']).'자까지입니다';
        }
        if (preg_match('/^(https?:\/\/)([^\/?#]*)/i', $url, $head) !== 1) {
            return '페이지 주소는 http:// · https:// 로 시작해야 합니다';
        }
        if (preg_match('/[{}]/', $head[2]) === 1) {
            return '{변수}는 주소의 경로 · 질의에만 넣을 수 있습니다(호스트에는 못 넣음)';
        }
        if ($head[2] === '' || preg_match('/[\s"\'<>\\\\`@]/', $head[2]) === 1) {
            return '페이지 주소의 호스트를 읽을 수 없습니다';
        }
        if (preg_match('/[\s"\'<>\\\\`]/u', (string) preg_replace('/\{[a-z_][a-z0-9_]*\}/', '', $url)) === 1) {
            return '페이지 주소에 공백 · 따옴표 · 꺾쇠는 쓸 수 없습니다';
        }

        return null;
    }

    public static function selectorError(string $selector): ?string
    {
        if ($selector === '') {
            return null;
        }
        if (mb_strlen($selector) > self::LIMITS['selector']) {
            return '보여 줄 부분(선택자)은 '.self::LIMITS['selector'].'자까지입니다';
        }
        if (preg_match(self::SELECTOR, $selector) !== 1 || preg_match('/[+~(]/', $selector) === 1) {
            return '보여 줄 부분은 태그 · #id · .class · [속성] 과 공백 · > · 쉼표로만 적어 주세요(예: main#product, div.contents_area)';
        }

        return null;
    }

    /**
     * 웹 콘텐츠 노드 설정의 오류(노드 이름 $title 을 앞에 붙인 문장)
     *
     * @return list<string>
     */
    public static function errors(mixed $cfg, string $title): array
    {
        $c = is_object($cfg) || is_array($cfg) ? json_decode((string) json_encode($cfg), true) : [];
        $c = is_array($c) ? $c : [];
        $T = $title;
        $L = self::LIMITS;
        $out = [];
        $from = $c['from'] ?? null;
        if ($from !== null && $from !== 'url' && $from !== 'html') {
            $out[] = "{$T}: 가져올 곳은 「주소로 가져오기」 · 「직접 입력」 중 하나여야 합니다";
        }
        if ($from === 'html') {
            $html = self::str($c['html'] ?? '');
            if (trim($html) === '') {
                $out[] = "{$T}: 붙여 넣은 HTML 이 비어 있습니다";
            }
            if (mb_strlen($html) > $L['html']) {
                $out[] = "{$T}: 붙여 넣은 HTML 은 ".number_format($L['html']).'자까지입니다';
            }
        } else {
            $e = self::urlError(trim(self::str($c['url'] ?? '')));
            if ($e !== null) {
                $out[] = "{$T}: {$e}";
            }
        }
        $se = self::selectorError(trim(self::str($c['selector'] ?? '')));
        if ($se !== null) {
            $out[] = "{$T}: {$se}";
        }
        foreach (['title' => '카드 제목은', 'desc' => '설명은', 'failText' => '불러오지 못했을 때 문구는'] as $key => $label) {
            if (mb_strlen(self::str($c[$key] ?? '')) > $L[$key]) {
                $out[] = "{$T}: {$label} {$L[$key]}자까지입니다";
            }
        }
        if (array_key_exists('display', $c) && $c['display'] !== 'card' && $c['display'] !== 'sheet') {
            $out[] = "{$T}: 표시 방식은 「대화창 카드」 · 「전체 화면 시트」 중 하나여야 합니다";
        }
        if (array_key_exists('open', $c) && $c['open'] !== 'button' && $c['open'] !== 'auto') {
            $out[] = "{$T}: 열리는 방식은 「버튼을 눌러서」 · 「도착하면 자동으로」 중 하나여야 합니다";
        }
        // 노드 CSS — 목록 CSS 와 같은 검사(상한 8,000자 포함), 상자는 .web
        foreach (ListRules::cssErrors(self::str($c['css'] ?? ''), 'web') as $error) {
            $out[] = "{$T}: {$error}";
        }
        if (strlen((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > $L['cfgBytes']) {
            $out[] = "{$T}: 웹 콘텐츠 설정이 ".($L['cfgBytes'] / 1024).'KB 를 넘습니다';
        }

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : '';
    }
}
