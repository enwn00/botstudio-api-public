<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bots', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->string('name', 80);
            $table->string('description', 200)->default('');
            $table->json('channels');
            $table->date('created_on')->nullable();
            // 인텐트·컨텍스트·평가 세트는 봇 단위 설정이라 지금은 JSON 칸으로 둔다(정규화는 후속).
            $table->json('intents');
            $table->json('contexts');
            $table->json('evals');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bots');
    }
};
