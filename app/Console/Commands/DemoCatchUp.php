<?php

namespace App\Console\Commands;

use App\Models\Bot;
use App\Support\ReleasePublisher;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('demo:catch-up')]
#[Description('이미 있는 예시 봇에 처음 데이터의 새 시나리오 · 인텐트를 더하고 고친 노드(옛 모양 그대로인 것만)를 바꾼 뒤 새 릴리스를 보낸다 — 다른 봇은 건드리지 않는다(로컬 전용)')]
class DemoCatchUp extends Command
{
    public function handle(ReleasePublisher $releases): int
    {
        if (! app()->isLocal()) {
            $this->error('로컬에서만 쓸 수 있습니다.');

            return self::FAILURE;
        }
        $added = DB::transaction(fn (): array => (new PrototypeSeeder)->addMissing());
        if ($added === []) {
            $this->info('더할 것이 없습니다 — 예시 봇이 처음 데이터를 이미 따라잡았습니다.');

            return self::SUCCESS;
        }
        foreach ($added as $botId => $what) {
            $this->info("{$botId}: 인텐트 ".(implode(', ', $what['intents']) ?: '없음').' · 시나리오 '.(implode(', ', $what['flows']) ?: '없음').' 더함 · 노드 '.(implode(', ', $what['nodes']) ?: '없음').' 바꿈 · 변수 '.count($what['contexts']).'개 등록');
            $release = $releases->sync(Bot::findOrFail($botId), 'demo_catch_up');
            $this->line($release ? "  릴리스 {$release->number} 를 만들어 보냄" : '  바뀐 내용이 없어 릴리스를 만들지 않음');
        }

        return self::SUCCESS;
    }
}
