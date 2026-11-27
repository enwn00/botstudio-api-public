<?php

namespace App\Support\Drafting;

/**
 * 시나리오 초안을 만드는 언어 모델. 구조화 출력(JSON 스키마)으로 받는다.
 * 테스트에서는 가짜로 바꿔 끼운다(실제 모델을 부르지 않는다).
 */
interface DraftModel
{
    /**
     * @param  array<string, mixed>  $schema  응답이 따라야 할 JSON 스키마
     * @return array{text: string, stop: string, model: string}
     */
    public function complete(string $system, string $prompt, array $schema): array;
}
