<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 봇 로고 그림 — 봇마다 하나. 그림 바이트는 여기에, 모양(종류 · 크기 · 해시)은 봇 설정의 스킨에 둔다(봇 목록을 읽을 때 그림까지 읽지 않게) */
    public function up(): void
    {
        Schema::create('bot_logos', function (Blueprint $table): void {
            $table->string('bot_id', 40)->primary();
            $table->string('type', 20);
            $table->string('hash', 64);
            $table->mediumText('data');
            $table->timestamps();
            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_logos');
    }
};
