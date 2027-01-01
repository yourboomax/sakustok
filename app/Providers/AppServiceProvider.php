<?php

namespace App\Providers;

use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminNotifications;
use App\Services\AdminTwoFactorPolicy;
use App\Services\Games\MimihRegionLookup;
use App\Services\Games\RegionLookup;
use App\Services\SecurityEvents;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierDriver;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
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
        Gate::define('reseller', fn (User $user) => $user->role === 'member' && $user->hasVerifiedEmail() && ! $user->isFrozen());
        Gate::define('active-account', fn (User $user) => ! $user->isFrozen());
        Gate::define('admin', fn (User $user) => $user->isAdmin());
        Gate::define('manage-two-factor', fn (User $user) => $user->role !== 'admin'
            || $user->hasTwoFactor() || ! AdminTwoFactorPolicy::postponed());
        Paginator::defaultView('components.pagination');
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
        Event::listen([
            Login::class, Failed::class,
            Lockout::class, Logout::class,
        ], [SecurityEvents::class, 'authentication']);
        Event::listen(RequestHandled::class, [SecurityEvents::class, 'response']);

        Event::listen(Verified::class, static function (Verified $event) {
            if ($event->user->role === 'member') {
                AdminNotifications::publish('member.verified', $event->user->id);
            }
        });
        Deposit::saved([AdminNotifications::class, 'deposit']);
        Transaction::created(static fn (Transaction $order) => AdminNotifications::order($order, 'new'));
        Transaction::updated(static function (Transaction $order) {
            if ($order->wasChanged('needs_review') && $order->needs_review) {
                AdminNotifications::order($order, 'review');
            }
            if ($order->wasChanged('refunded_amount') && $order->refunded_amount > 0) {
                AdminNotifications::order($order, 'partial');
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
        $this->app->bind(RegionLookup::class, MimihRegionLookup::class);
        $this->app->bind(SupplierDriver::class, fn () => match (true) {
            TradingMode::current() === 'mock' => new MockDriver,
            SupplierRegistry::primary() === SupplierRegistry::OMNISAKU => new OmnisakuDriver,
            default => new DigiflazzDriver,
        });
    }
}
