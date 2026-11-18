<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait ReadsJsonBody
{
    /**
     * 본문을 객체로 읽는다. $request->input() 은 연관 배열로 풀어 빈 객체 {} 를 [] 로 바꾸므로 그래프에는 쓰지 않는다.
     */
    protected function jsonBody(Request $request): object
    {
        $body = json_decode($request->getContent() ?: '{}');
        if (! is_object($body)) {
            throw ValidationException::withMessages(['body' => 'JSON 객체를 보내 주세요.']);
        }

        return $body;
    }

    /** @param list<string> $messages */
    protected function failWith(string $field, array $messages): never
    {
        throw ValidationException::withMessages([$field => $messages]);
    }

    protected function toArray(mixed $value): array
    {
        return json_decode(json_encode($value ?? []), true) ?? [];
    }
}
