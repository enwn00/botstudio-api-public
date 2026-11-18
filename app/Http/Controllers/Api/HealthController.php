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
        ]]);
    }
}
