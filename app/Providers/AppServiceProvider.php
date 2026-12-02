<?php

namespace App\Providers;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Services\WahaHttpClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WahaGatewayInterface::class, function (): WahaHttpClient {
            return new WahaHttpClient(
                baseUrl: (string) config('waha.base_url'),
                apiKey: (string) config('waha.api_key'),
                connectTimeout: (int) config('waha.connect_timeout', 5),
                timeout: (int) config('waha.timeout', 25),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
