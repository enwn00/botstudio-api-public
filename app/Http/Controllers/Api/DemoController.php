<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bot;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DemoController extends Controller
{
    /** 시안 처음 데이터로 되돌린다. 운영 환경에서는 막는다. */
    public function reset(): JsonResponse
    {
        abort_unless(app()->isLocal(), 403, '로컬에서만 쓸 수 있습니다.');

        DB::transaction(function () {
            Bot::query()->delete();
            (new PrototypeSeeder)->run();
        });

        return response()->json(['data' => ['reset' => true]]);
    }
}
