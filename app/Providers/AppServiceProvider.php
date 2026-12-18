<?php

namespace App\Providers;

use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TradingMode;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SupplierDriver::class, fn () => TradingMode::current() === 'mock'
            ? new MockDriver : new DigiflazzDriver);
    }
}
