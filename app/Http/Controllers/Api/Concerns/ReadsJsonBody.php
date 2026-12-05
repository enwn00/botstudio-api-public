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

    /**
     * 본문의 글자 칸을 읽는다. 없거나 null 이면 $default, 글자가 아니면(배열 · 객체 · 숫자 · 참거짓) 422.
     * (string) 으로 바로 바꾸면 배열 · 객체에서 PHP 오류가 나 500 이 되므로(3-10) 본문의 글자 칸은 모두 이것으로 읽는다.
     */
    protected function textField(object $body, string $field, string $default = ''): string
    {
        $value = $body->{$field} ?? null;
        if ($value === null) {
            return $default;
        }
        if (! is_string($value)) {
            $this->failWith($field, ["{$field} 값은 글자로 넣어 주세요."]);
        }

        return $value;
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
