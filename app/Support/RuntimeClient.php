<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 대화 실행 서비스(botstudio-runtime)의 내부 API 를 부르는 곳. 나눠 가진 비밀(X-Internal-Secret)을 싣는다.
 * 릴리스 전달(ReleasePublisher)과 미리보기 중계(PreviewController)가 함께 쓴다.
 */
final class RuntimeClient
{
    /** 주소가 비어 있으면 부르지 않는다(로컬에서 설계 서비스만 띄울 때). */
    public function configured(): bool
    {
        return $this->url() !== '';
    }

    public function url(): string
    {
        return rtrim((string) config('services.runtime.url'), '/');
    }

    /** 오래 기다리지 않는 요청. 미리보기처럼 엔진이 일하는 요청은 $timeoutSeconds 를 늘려 준다. */
    public function request(int $timeoutSeconds = 5): PendingRequest
    {
        return Http::withHeaders(['X-Internal-Secret' => (string) config('services.runtime.secret')])->connectTimeout(2)->timeout($timeoutSeconds)->acceptJson();
    }

    /**
     * JSON 을 그대로 실어 POST 한다. 그래프의 빈 객체 {} 가 [] 로 바뀌지 않게 직접 인코딩한다.
     *
     * @param  array<string, mixed>  $payload
     */
    public function postJson(string $path, array $payload, int $timeoutSeconds = 5): Response
    {
        return $this->request($timeoutSeconds)
            ->withBody(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json')
            ->post($this->url().$path);
    }
}
