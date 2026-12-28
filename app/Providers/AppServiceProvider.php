<?php

namespace App\Providers;

use App\Services\Ghl\FakeGhlClient;
use App\Services\Ghl\GhlClient;
use App\Services\Ghl\RealGhlClient;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Choose the GHL implementation from GHL_DRIVER.
        $this->app->bind(GhlClient::class, function () {
            return match (config('services.ghl.driver')) {
                'fake' => new FakeGhlClient,
                'real' => new RealGhlClient,
                default => throw new InvalidArgumentException('GHL_DRIVER must be "fake" or "real".'),
            };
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
