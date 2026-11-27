<?php

namespace App\Support;

/**
 * 지식 문서(마크다운)를 검색할 조각으로 나눈다.
 * 제목(#, ##, ###)마다 한 조각이고, 긴 단락은 MAX_CHARS 안으로 다시 나눈다. 조각마다 「문서 제목 › 소제목」 경로를 붙여
 * 근거를 「환불 규정 › 제2조 취소 수수료」처럼 정확히 보여 줄 수 있게 한다.
 * 같은 입력이면 같은 조각 · 같은 hash 가 나온다 — 대화 실행 서비스는 hash 로 이미 임베딩한 조각을 다시 임베딩하지 않는다.
 */
final class KnowledgeChunker
{
    /** 조각 하나의 최대 글자 수(한국어 약 300~400 토큰) */
    public const MAX_CHARS = 700;

    /**
     * @return list<array{id: string, doc: string, heading: string, text: string, hash: string}>
     */
    public static function chunks(string $docKey, string $title, string $markdown): array
    {
        $chunks = [];
        foreach (self::sections($title, $markdown) as [$heading, $text]) {
            foreach (self::split($text) as $piece) {
                $chunks[] = [
                    'id' => $docKey.'#'.(count($chunks) + 1),
                    'doc' => $docKey,
                    'heading' => $heading,
                    'text' => $piece,
                    'hash' => hash('sha256', $heading."\n".$piece),
                ];
            }
        }

        return $chunks;
    }

    /**
     * 제목 단위로 나눈 [제목 경로, 본문] 목록. 본문이 없는 제목은 건너뛴다.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function sections(string $title, string $markdown): array
    {
        $lines = preg_split('/\R/u', str_replace("\t", '    ', $markdown)) ?: [];
        $path = [];
        $body = [];
        $sections = [];
        $flush = function () use (&$sections, &$body, &$path, $title): void {
            $text = trim(implode("\n", $body));
            if ($text !== '') {
                $sections[] = [implode(' › ', array_values(array_filter([$title, ...$path], fn (string $part): bool => $part !== ''))), $text];
            }
            $body = [];
        };
        foreach ($lines as $line) {
            if (preg_match('/^(#{1,3})\s+(.+?)\s*#*\s*$/u', $line, $match)) {
                $flush();
                $level = strlen($match[1]);
                $heading = trim($match[2]);
                // 맨 위 제목(#)이 문서 제목과 같으면 경로에 두 번 넣지 않는다
                $path = array_slice($path, 0, $level - 1);
                $path = array_pad($path, $level - 1, '');
                $path[$level - 1] = ($level === 1 && $heading === $title) ? '' : $heading;

                continue;
            }
            $body[] = $line;
        }
        $flush();

        return $sections;
    }

    /**
     * 긴 본문을 단락(빈 줄) 단위로 MAX_CHARS 안에 모은다. 한 단락이 너무 길면 문장 끝이나 공백에서 자른다.
     *
     * @return list<string>
     */
    private static function split(string $text): array
    {
        if (mb_strlen($text) <= self::MAX_CHARS) {
            return [$text];
        }
        $pieces = [];
        $current = '';
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $paragraph) {
            foreach (self::cut(trim($paragraph)) as $part) {
                if ($current !== '' && mb_strlen($current) + 2 + mb_strlen($part) > self::MAX_CHARS) {
                    $pieces[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $part : $current."\n\n".$part;
            }
        }
        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * 단락 하나를 MAX_CHARS 안의 조각들로. 문장 끝(. ? ! 다. 요.) 뒤의 공백에서 먼저 자르고, 없으면 공백에서 자른다.
     *
     * @return list<string>
     */
    private static function cut(string $paragraph): array
    {
        $parts = [];
        while (mb_strlen($paragraph) > self::MAX_CHARS) {
            $head = mb_substr($paragraph, 0, self::MAX_CHARS);
            $at = max((int) mb_strrpos($head, '. '), (int) mb_strrpos($head, '? '), (int) mb_strrpos($head, '! '), (int) mb_strrpos($head, "\n"));
            if ($at < self::MAX_CHARS / 2) {
                $at = (int) mb_strrpos($head, ' ');
            }
            if ($at < self::MAX_CHARS / 2) {
                $at = self::MAX_CHARS - 1;
            }
            $parts[] = trim(mb_substr($paragraph, 0, $at + 1));
            $paragraph = trim(mb_substr($paragraph, $at + 1));
        }
        if ($paragraph !== '') {
            $parts[] = $paragraph;
        }

        return $parts;
    }
}
