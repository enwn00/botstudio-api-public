<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 릴리스 — 「지금 고객에게 나가야 하는 봇 한 벌」(공개 스냅샷)과, 대화 실행 서비스에 전달했는지.
     * 먼저 여기에 저장하고 나서 보낸다. 실행 서비스가 죽어 있어도 관리자의 저장은 되고, 못 보낸 것은 나중에 다시 보낸다.
     */
    public function up(): void
    {
        Schema::create('bot_releases', function (Blueprint $table): void {
            $table->id();
            // 외래 키를 걸지 않는다 — 봇을 지우고 다시 만들어도(처음 데이터로 되돌리기) 번호가 이어져야 한다.
            // 실행 서비스는 번호가 가장 큰 릴리스를 「지금 것」으로 보기 때문에, 번호가 1부터 다시 시작하면 옛 것이 계속 나간다.
            $table->string('bot_id', 40);
            $table->unsignedInteger('number');
            $table->string('reason', 40);
            $table->char('content_hash', 64);
            $table->json('snapshot');
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['bot_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_releases');
    }
};
