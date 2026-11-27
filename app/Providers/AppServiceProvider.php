<?php

namespace App\Providers;

use App\Support\Drafting\ClaudeDraftModel;
use App\Support\Drafting\DraftModel;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 말로 만들기의 언어 모델 — 키가 있을 때만 묶는다(없으면 컨트롤러가 503 으로 알린다)
        if ((string) config('services.anthropic.key') !== '') {
            $this->app->singleton(DraftModel::class, fn (): DraftModel => new ClaudeDraftModel(
                (string) config('services.anthropic.key'),
                (string) config('services.anthropic.model'),
                (float) config('services.anthropic.timeout'),
            ));
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
