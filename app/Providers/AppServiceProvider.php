<?php

namespace App\Providers;

use App\Agent\ToolRegistry;
use App\Agent\Tools\ApplyCouponTool;
use App\Agent\Tools\CalculateShippingTool;
use App\Agent\Tools\GetReturnPolicyTool;
use App\Agent\Tools\QueryLogisticsTool;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchProductTool;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class, fn (): ToolRegistry => new ToolRegistry([
            new QueryOrderTool,
            new QueryLogisticsTool,
            new GetReturnPolicyTool,
            new SearchProductTool,
            new CalculateShippingTool,
            new ApplyCouponTool,
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
