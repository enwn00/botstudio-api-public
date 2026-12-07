<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 공개한 판의 그래프 — 이전 판과 초안을 견주고, 이전 판을 초안으로 되돌리는 데 쓴다. 이 칸을 넣기 전에 공개한 판은 비어 있다. */
    public function up(): void
    {
        Schema::table('flow_publishes', function (Blueprint $table): void {
            $table->json('graph')->nullable()->after('memo');
            $table->index(['bot_id', 'flow_key', 'version']);
        });
    }

    public function down(): void
    {
        Schema::table('flow_publishes', function (Blueprint $table): void {
            $table->dropIndex(['bot_id', 'flow_key', 'version']);
            $table->dropColumn('graph');
        });
    }
};
