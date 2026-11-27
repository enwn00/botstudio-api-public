<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 지식 문서 — 봇이 고객 질문에 근거로 쓰는 마크다운 문서. 시나리오처럼 초안(body)과 공개본(live_body)을 따로 둔다.
     * 공개본만 조각으로 나뉘어 릴리스에 실리고, 대화 실행 서비스가 그 조각에서 찾는다.
     */
    public function up(): void
    {
        Schema::create('knowledge_docs', function (Blueprint $table) {
            $table->id();
            $table->string('bot_id', 40);
            // 「문서 검색」 노드가 이 키로 찾을 문서를 고른다 — 봇 안에서만 유일하면 된다
            $table->string('doc_key', 40);
            $table->string('title', 80);
            $table->longText('body');
            $table->string('live_title', 80)->nullable();
            $table->longText('live_body')->nullable();
            $table->unsignedInteger('live_version')->nullable();
            $table->timestamp('live_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'doc_key']);
            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_docs');
    }
};
