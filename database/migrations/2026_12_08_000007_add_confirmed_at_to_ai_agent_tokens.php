<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AI 봇 만들기 — 관리자가 계획을 확인한 때. 비어 있으면 도구 경로의 쓰기를 막는다(대화 상태로 막는 서버 쪽 두 번째 벽).
     */
    public function up(): void
    {
        Schema::table('ai_agent_tokens', function (Blueprint $table): void {
            $table->timestamp('confirmed_at')->nullable()->after('made');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_tokens', function (Blueprint $table): void {
            $table->dropColumn('confirmed_at');
        });
    }
};
