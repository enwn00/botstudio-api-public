<?php

namespace Database\Factories;

use App\Models\Bot;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Bot>
 */
class BotFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => 'b'.Str::lower(Str::random(10)),
            'name' => fake()->company(),
            'description' => '',
            'channels' => ['웹 채팅'],
            'created_on' => now()->toDateString(),
            'intents' => [['name' => '예약 변경', 'desc' => '', 'examples' => [['text' => '예약 변경할게요', 'trained' => true]], 'slots' => [], 'answer' => '']],
            'entities' => [],
            'contexts' => [],
            'evals' => [],
        ];
    }
}
