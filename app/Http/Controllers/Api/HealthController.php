<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'ok' => true,
            'php' => PHP_VERSION,
            'laravel' => Application::VERSION,
            'database' => DB::connection()->getDriverName().' '.DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION),
            'time' => now()->format('Y-m-d H:i:s T'),
            // 읽기 전용 데모인지 — 관리자 화면이 안내를 띄우는 데 쓴다
            'readOnly' => (bool) config('demo.read_only'),
            // 「처음 데이터로 되돌리기」를 쓸 수 있는지(로컬 개발 환경에서만) — 쓸 수 없는 곳에서는 화면이 단추를 보이지 않는다
            'resettable' => app()->isLocal() && ! config('demo.read_only'),
        ]]);
    }
}
