<?php

namespace Database\Factories;

use App\Models\Bot;
use App\Models\KnowledgeDoc;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<KnowledgeDoc>
 */
class KnowledgeDocFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bot_id' => Bot::factory(),
            'doc_key' => 'k'.Str::lower(Str::random(8)),
            'title' => '환불 규정',
            'body' => "## 제2조 취소 수수료\n예약 시작 24시간 전까지는 무료로 취소할 수 있습니다.",
            'position' => 0,
        ];
    }

    /** 초안을 그대로 공개한 상태 */
    public function published(int $version = 1): static
    {
        return $this->state(fn (array $attributes): array => [
            'live_title' => $attributes['title'],
            'live_body' => $attributes['body'],
            'live_version' => $version,
            'live_at' => now(),
        ]);
    }
}
