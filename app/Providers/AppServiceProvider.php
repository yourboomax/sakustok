<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TradingMode;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('admin', fn (User $user) => $user->isAdmin());
        Paginator::defaultView('components.pagination');
    }

    public function register(): void
    {
        $this->app->bind(SupplierDriver::class, fn () => TradingMode::current() === 'mock'
            ? new MockDriver : new DigiflazzDriver);
    }
}
