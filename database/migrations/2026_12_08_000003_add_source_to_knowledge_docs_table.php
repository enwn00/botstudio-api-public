<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 문서를 어디서 가져왔나 — 웹 주소(다시 가져오기에 쓴다)나 PDF 파일 이름, 가져온 때. 직접 쓴 문서는 비어 있다 */
    public function up(): void
    {
        Schema::table('knowledge_docs', function (Blueprint $table): void {
            $table->string('source_kind', 8)->nullable()->after('body');
            $table->string('source_url', 2000)->nullable()->after('source_kind');
            $table->string('source_name', 200)->nullable()->after('source_url');
            $table->timestamp('fetched_at')->nullable()->after('source_name');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_docs', function (Blueprint $table): void {
            $table->dropColumn(['source_kind', 'source_url', 'source_name', 'fetched_at']);
        });
    }
};
