<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI 봇 만들기 — 실행 하나에만 쓰는 짧은 토큰. 대화 실행 서비스가 도구를 실행할 때 관리자 로그인 대신 싣는다.
     * 토큰 원문은 두지 않고 해시만 둔다. made 에는 이 실행이 새로 만든 시나리오 · 지식 문서 키를 적는다(고칠 수 있는 것은 그것뿐).
     */
    public function up(): void
    {
        Schema::create('ai_agent_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('bot_id', 40);
            $table->string('run_id', 32)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->json('made')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
            $table->index(['bot_id', 'run_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_tokens');
    }
};
