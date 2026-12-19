<?php

namespace App\Providers;

use App\Models\User;
use App\Services\SecurityEvents;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TradingMode;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('admin', fn (User $user) => $user->isAdmin());
        Paginator::defaultView('components.pagination');
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
        Event::listen([
            Login::class, Failed::class,
            Lockout::class, Logout::class,
        ], [SecurityEvents::class, 'authentication']);
        Event::listen(RequestHandled::class, [SecurityEvents::class, 'response']);
    }

    public function register(): void
    {
        $this->app->bind(SupplierDriver::class, fn () => TradingMode::current() === 'mock'
            ? new MockDriver : new DigiflazzDriver);
    }
}
