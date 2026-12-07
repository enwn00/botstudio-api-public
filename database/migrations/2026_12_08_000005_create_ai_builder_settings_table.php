<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI 봇 만들기 설정 — 한 줄만 쓴다. 관리자가 화면에서 넣은 Claude 키(앱 키로 암호화)와 모드.
     * 서버 환경 변수 키(ANTHROPIC_API_KEY, 답 만들기 · 말로 만들기용)와 섞지 않는다.
     */
    public function up(): void
    {
        Schema::create('ai_builder_settings', function (Blueprint $table): void {
            $table->id();
            $table->text('anthropic_key')->nullable();
            $table->string('key_last4', 4)->nullable();
            $table->timestamp('key_saved_at')->nullable();
            $table->string('mode', 10)->default('auto');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_builder_settings');
    }
};
