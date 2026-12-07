<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;

/**
 * 지식 문서 넣기 — PDF 파일과 웹 주소를 대화 실행 서비스에 보내 마크다운 본문으로 받는다.
 * 웹 페이지는 대화 실행 서비스의 안전한 가져오기(내부 · 사설 주소 막음)로만 받는다. 설계 서비스는 바깥 주소를 직접 부르지 않는다.
 */
final class KnowledgeImporter
{
    /** PDF 크기 상한(KB) — 대화 실행 서비스의 상한(10MB)과 같다 */
    public const PDF_MAX_KB = 10 * 1024;

    /** PDF 를 읽는 데 기다리는 시간(초) */
    private const TIMEOUT_SECONDS = 30;

    public function __construct(private readonly RuntimeClient $runtime) {}

    /** @return array{title: string, body: string, truncated: bool, url: string} */
    public function url(string $url): array
    {
        $data = $this->call('/internal/knowledge/import-url', ['url' => $url], 'url');

        return ['title' => (string) ($data['title'] ?? ''), 'body' => (string) ($data['body'] ?? ''), 'truncated' => (bool) ($data['truncated'] ?? false), 'url' => (string) ($data['url'] ?? $url)];
    }

    /** @return array{title: string, body: string, truncated: bool, pages: int} */
    public function pdf(string $bytes, string $fileName): array
    {
        $data = $this->call('/internal/knowledge/import-pdf', ['fileName' => $fileName, 'data' => base64_encode($bytes)], 'file');

        return ['title' => (string) ($data['title'] ?? ''), 'body' => (string) ($data['body'] ?? ''), 'truncated' => (bool) ($data['truncated'] ?? false), 'pages' => (int) ($data['pages'] ?? 0)];
    }

    /**
     * 실패는 고칠 칸($field)에 문장으로 돌려준다.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $path, array $payload, string $field): array
    {
        if (! $this->runtime->configured()) {
            throw ValidationException::withMessages([$field => '대화 실행 서비스 주소가 없어 가져올 수 없습니다.']);
        }
        try {
            $response = $this->runtime->postJson($path, $payload, self::TIMEOUT_SECONDS);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([$field => '대화 실행 서비스에 닿지 못했습니다. 잠시 뒤 다시 해 주세요.']);
        }
        if ($response->status() === 422) {
            throw ValidationException::withMessages([$field => (string) $response->json('message', '가져오지 못했습니다.')]);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw ValidationException::withMessages([$field => "대화 실행 서비스가 받지 않았습니다({$response->status()})."]);
        }

        return $response->json();
    }
}
