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
#[Description('이미 있는 예시 봇에 처음 데이터의 새 시나리오 · 인텐트만 더하고 새 릴리스를 보낸다 — 다른 봇과 있는 시나리오는 건드리지 않는다(로컬 전용)')]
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
            $this->info("{$botId}: 인텐트 ".(implode(', ', $what['intents']) ?: '없음').' · 시나리오 '.(implode(', ', $what['flows']) ?: '없음').' 더함');
            $release = $releases->sync(Bot::findOrFail($botId), 'demo_catch_up');
            $this->line($release ? "  릴리스 {$release->number} 를 만들어 보냄" : '  바뀐 내용이 없어 릴리스를 만들지 않음');
        }

        return self::SUCCESS;
    }
}
