<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 대화 단위 회귀 시험 — 봇 테스트에서 저장한 대화 하나(시작 입력값 · 턴마다 보낸 입력과 기대 응답 · 지나간 노드). 공개 전에 한꺼번에 다시 돌려 견준다. */
    public function up(): void
    {
        Schema::create('regression_tests', function (Blueprint $table) {
            $table->id();
            $table->string('bot_id', 40);
            $table->string('name', 80);
            $table->json('body');
            $table->timestamps();

            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regression_tests');
    }
};
