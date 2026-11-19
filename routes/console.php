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
