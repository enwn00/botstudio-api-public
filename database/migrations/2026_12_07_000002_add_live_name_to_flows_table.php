<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 공개할 때의 시나리오 이름 — 릴리스(고객에게 나가는 것)는 초안 이름이 아니라 이 이름을 쓴다. 비어 있으면(예전 공개본) 지금 이름 */
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->string('live_name', 80)->nullable()->after('live_version');
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table): void {
            $table->dropColumn('live_name');
        });
    }
};
