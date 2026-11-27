<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 못 보낸 릴리스를 1분마다 다시 보내고, 지운 봇을 내린다 — 대화 실행 서비스가 다시 뜨면 사람이 [다시 보내기]를 누르지 않아도 따라잡는다.
// 앞 차례가 아직 도는 중이면(실행 서비스가 느릴 때) 겹쳐 돌리지 않는다. 돌리는 쪽은 compose 의 api-scheduler(schedule:work)다.
Schedule::command('releases:deliver')->everyMinute()->withoutOverlapping();

// 릴리스는 내용이 바뀔 때마다 한 벌씩 늘어난다. 전달이 끝난 옛 것을 새벽에 한 번 지운다(봇마다 최신 RELEASE_KEEP 건은 남긴다).
// 대화 실행 서비스는 릴리스를 받을 때 자기 쪽 것을 따로 정리한다 — 하던 대화가 묶인 릴리스를 아는 것은 그쪽이다.
Schedule::command('releases:prune')->dailyAt('04:10')->withoutOverlapping();
