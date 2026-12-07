<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 보관한 흐름 — 목록에서 숨기고 늘 꺼 둔다. 지우지 않으므로 그래프 · 공개 이력이 남고, 언제든 보관을 풀 수 있다. */
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->boolean('archived')->default(false)->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->dropColumn('archived');
        });
    }
};
