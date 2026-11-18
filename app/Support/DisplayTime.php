<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** 화면에 보이는 짧은 시각(예: 11/10 18:20). 시안의 표기와 같다. */
final class DisplayTime
{
    public static function short(?Carbon $time): string
    {
        return $time === null ? '' : $time->timezone(config('app.timezone'))->format('m/d H:i');
    }
}
