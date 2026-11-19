<?php

namespace App\Console\Commands;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Support\ReleasePublisher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('releases:deliver {--sync : 릴리스가 없거나 내용이 달라진 봇은 새 릴리스를 먼저 만든다} {--latest : 봇마다 마지막 릴리스를 다시 보낸다(실행 서비스의 저장소를 비웠을 때)}')]
#[Description('대화 실행 서비스에 못 보낸 릴리스를 다시 보내고, 지운 봇을 내린다')]
class DeliverReleases extends Command
{
    public function handle(ReleasePublisher $releases): int
    {
        if ($this->option('latest')) {
            $latestIds = BotRelease::query()->selectRaw('MAX(id) as id')->groupBy('bot_id')->pluck('id');
            BotRelease::query()->whereIn('id', $latestIds)->update(['delivered_at' => null]);
        }
        // 지운 봇부터 내린다 — 그 봇의 못 보낸 릴리스가 아래에서 다시 나가지 않게
        $withdrawn = $releases->withdrawRemoved();
        if ($withdrawn !== []) {
            $this->info('지운 봇을 내림: '.implode(', ', $withdrawn));
        }
        $deliveredBefore = BotRelease::query()->whereNotNull('delivered_at')->count();
        if ($this->option('sync')) {
            // 새 릴리스는 만들면서 바로 보낸다
            Bot::query()->orderBy('id')->each(fn (Bot $bot) => $releases->sync($bot, 'synced'));
        }

        $releases->deliverPending();
        $delivered = BotRelease::query()->whereNotNull('delivered_at')->count() - $deliveredBefore;
        $left = BotRelease::query()->pending()->count();
        $this->info("전달 {$delivered}건, 남은 것 {$left}건");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
