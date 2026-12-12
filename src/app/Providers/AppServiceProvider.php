<?php

namespace App\Providers;

use App\Services\EvaluationDraft\EvaluationDraftGenerator;
use App\Services\EvaluationDraft\GeminiEvaluationDraftGenerator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 愛犬性格診断のアドバイスの AI の自動生成は Gemini で行う（要件定義書 6-16-19、architecture.md 2-5-1）
        $this->app->bind(EvaluationDraftGenerator::class, GeminiEvaluationDraftGenerator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Bootstrap 5のページネーションを使用
        Paginator::useBootstrapFive();
    }
}
