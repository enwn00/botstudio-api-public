<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 고객용 이름 — 흐름 전환 확인 질문(「하시던 「…」은 그만두고 …」)에 고객에게 보이는 이름.
     * 비어 있으면 지금처럼 시나리오 이름을 쓴다. 공개할 때의 값을 따로 둔다(live_name 과 같은 까닭).
     */
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->string('customer_name', 40)->nullable()->after('name');
            $table->string('live_customer_name', 40)->nullable()->after('live_name');
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->dropColumn(['customer_name', 'live_customer_name']);
        });
    }
};
