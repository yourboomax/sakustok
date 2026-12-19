<?php

namespace App\Http\Middleware;

use App\Services\BotGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GuardAgainstBots
{
    public function __construct(private BotGuard $guard) {}

    public function handle(Request $request, Closure $next, string $form): Response
    {
        $this->guard->check($request, $form);

        return $next($request);
    }
}
