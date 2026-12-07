<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 그 판의 고객용 이름 — 판끼리 견줄 때 쓴다. 이 칸을 넣기 전에 공개한 판은 비어 있다(운영 판은 flows.live_customer_name 으로 읽는다). */
    public function up(): void
    {
        Schema::table('flow_publishes', function (Blueprint $table): void {
            $table->string('customer_name', 40)->nullable()->after('flow_name');
        });
    }

    public function down(): void
    {
        Schema::table('flow_publishes', function (Blueprint $table): void {
            $table->dropColumn('customer_name');
        });
    }
};
