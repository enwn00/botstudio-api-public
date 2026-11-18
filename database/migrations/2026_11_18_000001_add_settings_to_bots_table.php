<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 챗봇 페이지에 보이는 것(스킨 · 인트로)을 봇마다 저장한다. 비어 있으면 App\Support\BotSettings 의 기본값을 쓴다. */
    public function up(): void
    {
        Schema::table('bots', function (Blueprint $table): void {
            $table->json('settings')->nullable()->after('evals');
        });
    }

    public function down(): void
    {
        Schema::table('bots', function (Blueprint $table): void {
            $table->dropColumn('settings');
        });
    }
};
