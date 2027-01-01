<?php

use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\GuardAgainstBots;
use App\Http\Middleware\ProtectAdminEntry;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Services\H2hException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_PROTO |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_HOST
        );
        // TrustConfiguredProxies wajib berjalan sebelum ForceHttps agar TLS termination di proxy tidak memicu loop 301.
        $middleware->remove(TrustProxies::class);
        $middleware->prepend([TrustConfiguredProxies::class, ForceHttps::class]);
        // Pertahankan input asli agar aturan digit margin sama dengan CLI.
        $middleware->trimStrings(except: ['default_margin']);
        // Periksa sebelum CSRF dan redirect guest, setelah sesi dapat dibaca.
        $middleware->web(prepend: [ProtectAdminEntry::class], append: [RequireAdminTwoFactor::class]);
        $middleware->appendToPriorityList(StartSession::class, ProtectAdminEntry::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->alias(['bot' => GuardAgainstBots::class, 'admin.2fa' => RequireAdminTwoFactor::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['extra_data', 'otp', 'code', 'recovery_codes', 'pin', 'pin_confirmation', 'current_pin', 'voucher_code', 'partner_code', 'review', 'quote', 'terms', 'binance_reference', 'receipt', 'check']);
        $exceptions->dontReport([H2hException::class]);
        $exceptions->render(function (Throwable $error, Request $request) {
            if ($request->is('api/*')) {
                $known = $error instanceof H2hException;
                $invalid = $error instanceof ValidationException;

                return response()->json([
                    'success' => false, 'code' => $known ? $error->reason : ($invalid ? '23' : '99'),
                    'message' => $known ? $error->getMessage() : ($invalid ? 'Data permintaan tidak valid.' : 'Permintaan tidak dapat diproses.'),
                ], $known ? $error->http : ($invalid ? 422 : ($error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500)));
            }
            // Jangan simpan isi percakapan bantuan di sesi. Formulir pengumuman admin tetap terpisah.
            if ($error instanceof ValidationException && ! $request->expectsJson()
                && $request->routeIs('tickets.store', 'tickets.reply', 'admin.tickets.reply', 'website.store')) {
                return back()->withErrors($error->errors())->withInput([]);
            }

            if ($error instanceof H2hException && ($request->routeIs('deposits.preview')
                || ($request->expectsJson() && $request->routeIs('deposits.store', 'deposits.continue', 'deposits.wallet', 'deposits.binance')))) {
                return response()->json(['message' => $error->getMessage()], $error->http)->header('Cache-Control', 'private, no-store');
            }
            if ($error instanceof H2hException && $request->routeIs('deposits.wallet')) {
                return to_route('deposits.history')->withErrors(['h2h' => $error->getMessage()]);
            }
            if ($error instanceof H2hException) {
                return back()->withErrors(['h2h' => $error->getMessage()]);
            }
        });
    })->create();
