<?php

namespace App\Console\Commands;

use App\Support\ReleasePublisher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('releases:prune {--keep= : 봇마다 남길 릴리스 수(없으면 RELEASE_KEEP 설정값)}')]
#[Description('전달이 끝난 옛 릴리스를 지운다 — 봇마다 최신 몇 건만 남긴다')]
class PruneReleases extends Command
{
    public function handle(ReleasePublisher $releases): int
    {
        $keep = (int) ($this->option('keep') ?? config('services.runtime.keep_releases'));
        if ($keep < 1) {
            $this->info('릴리스 정리가 꺼져 있습니다(RELEASE_KEEP 이 0).');

            return self::SUCCESS;
        }

        $removed = $releases->prune($keep);
        $this->info("옛 릴리스 {$removed}건을 지웠습니다(봇마다 최신 {$keep}건과 아직 못 보낸 것은 남김).");

        return self::SUCCESS;
    }
}
