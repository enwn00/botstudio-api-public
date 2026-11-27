<?php

namespace App\Support\Drafting;

use Anthropic\Client;

/**
 * Claude 로 초안을 만든다(공식 PHP SDK). 관리자 도구라 고객이 기다리는 요청보다 넉넉히 기다린다.
 * 생각(thinking)은 모델이 알아서 하고(Opus 5.5 는 끌 수 없음), 깊이는 effort 로 정한다.
 */
final class ClaudeDraftModel implements DraftModel
{
    private readonly Client $client;

    public function __construct(string $apiKey, private readonly string $model, float $timeoutSeconds)
    {
        $this->client = new Client(apiKey: $apiKey, requestOptions: ['timeout' => $timeoutSeconds, 'maxRetries' => 1]);
    }

    public function complete(string $system, string $prompt, array $schema): array
    {
        $message = $this->client->messages->create(
            maxTokens: 16000,
            messages: [['role' => 'user', 'content' => $prompt]],
            model: $this->model,
            outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            system: $system,
        );
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return ['text' => $text, 'stop' => (string) $message->stopReason, 'model' => (string) $message->model];
    }
}
