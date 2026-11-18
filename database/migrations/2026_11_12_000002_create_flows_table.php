<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flows', function (Blueprint $table) {
            $table->id();
            $table->string('bot_id', 40);
            // 「다른 흐름으로」 노드가 이 키로 가리킨다 — 봇 안에서만 유일하면 된다(봇 복사 때 같은 키를 쓴다).
            $table->string('flow_key', 40);
            $table->string('name', 80);
            $table->string('kind', 10);
            $table->boolean('active')->default(true);
            $table->json('graph');
            $table->unsignedInteger('live_version')->nullable();
            $table->json('live_graph')->nullable();
            $table->timestamp('live_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'flow_key']);
            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
        });

        Schema::create('flow_publishes', function (Blueprint $table) {
            $table->id();
            $table->string('bot_id', 40);
            $table->string('flow_key', 40);
            $table->string('flow_name', 80);
            $table->unsignedInteger('version');
            $table->string('memo', 200)->default('');
            $table->timestamp('published_at');

            $table->index(['bot_id', 'published_at']);
            $table->foreign('bot_id')->references('id')->on('bots')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_publishes');
        Schema::dropIfExists('flows');
    }
};
