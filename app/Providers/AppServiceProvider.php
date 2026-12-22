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
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('access-panel', fn (User $user) => $user->role !== 'admin' || ! $user->isFrozen());
        Gate::define('active-account', fn (User $user) => ! $user->isFrozen());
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
        Event::listen(JobProcessed::class, function (JobProcessed $event) {
            $queue = $event->job->getQueue();
            if ($event->connectionName !== 'sync' && in_array($queue, ['transactions', 'poller'], true)
                && ! $event->job->isReleased() && ! $event->job->hasFailed()) {
                rescue(fn () => cache()->put('operations.'.$queue, now()->timestamp, 86400));
            }
        });

        // Batas per IP melengkapi batas per email bawaan login, untuk menahan credential stuffing dan pendaftaran massal.
        RateLimiter::for('login-ip', fn (Request $request) => Limit::perMinute(20)->by('login:'.$request->ip()));
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by('register:'.$request->ip()),
            Limit::perDay(20)->by('register-day:'.$request->ip()),
        ]);
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by('reset:'.$request->ip()),
            Limit::perHour(10)->by('reset-hour:'.$request->ip()),
        ]);
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->numbers()->uncompromised()
            : Password::min(8));
    }

    public function register(): void
    {
        $this->app->bind(SupplierDriver::class, fn () => TradingMode::current() === 'mock'
            ? new MockDriver : new DigiflazzDriver);
    }
}
