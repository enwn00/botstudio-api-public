<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 추론에 쓰는 것을 봇마다 저장한다: 엔터티(봇이 만든 낱말 사전)와 추론 설정(확신 · 되묻기 기준, 마지막 학습 시각).
     * 인텐트는 예시 낱말(keys) 대신 예시 문장(examples)을 갖도록 모양을 바꾼다 — 이미 있던 낱말은 학습된 예시로 옮긴다.
     */
    public function up(): void
    {
        Schema::table('bots', function (Blueprint $table): void {
            $table->json('entities')->nullable()->after('intents');
            $table->json('nlu')->nullable()->after('entities');
        });

        $this->rewriteIntents(fn (array $intent): array => [
            'name' => (string) ($intent['name'] ?? ''),
            'desc' => (string) ($intent['desc'] ?? ''),
            'examples' => $intent['examples'] ?? array_map(
                fn (string $key): array => ['text' => $key, 'trained' => true],
                array_values(array_filter((array) ($intent['keys'] ?? []), 'is_string')),
            ),
            'slots' => $intent['slots'] ?? [],
            'answer' => (string) ($intent['answer'] ?? ''),
        ]);
    }

    /** 되돌리면 예시 문장이 다시 낱말(keys)이 된다. 엔터티 · 슬롯 · 간편 답변 · 학습 여부는 사라진다. */
    public function down(): void
    {
        $this->rewriteIntents(fn (array $intent): array => [
            'name' => (string) ($intent['name'] ?? ''),
            'keys' => array_values(array_map(fn (array $example): string => (string) ($example['text'] ?? ''), (array) ($intent['examples'] ?? []))),
        ]);

        Schema::table('bots', function (Blueprint $table): void {
            $table->dropColumn(['entities', 'nlu']);
        });
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $convert */
    private function rewriteIntents(callable $convert): void
    {
        DB::table('bots')->orderBy('id')->each(function (object $bot) use ($convert): void {
            $intents = json_decode((string) $bot->intents, true);
            if (! is_array($intents)) {
                return;
            }
            DB::table('bots')->where('id', $bot->id)->update([
                'intents' => json_encode(array_map($convert, array_values(array_filter($intents, 'is_array'))), JSON_UNESCAPED_UNICODE),
            ]);
        });
    }
};
