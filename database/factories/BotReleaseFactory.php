<?php

namespace Database\Factories;

use App\Models\BotRelease;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BotRelease>
 */
class BotReleaseFactory extends Factory
{
    /**
     * 아직 전달하지 못한 릴리스 1번.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bot_id' => 'b1',
            'number' => 1,
            'reason' => 'flow_published',
            'content_hash' => hash('sha256', fake()->unique()->uuid()),
            'snapshot' => (object) ['botId' => 'b1', 'release' => 1, 'name' => '봇', 'flows' => []],
            'delivered_at' => null,
            'attempts' => 0,
            'last_error' => null,
        ];
    }

    /** 실행 서비스가 받은 릴리스. */
    public function delivered(): static
    {
        return $this->state(fn (): array => ['delivered_at' => now()]);
    }
}
