<?php

namespace App\Http\Middleware;

use App\Services\AdminEntry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectAdminEntry
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('private.*')) {
            abort_unless(hash_equals(AdminEntry::segment(), $request->route('entry')), 404);
            $request->route()->forgetParameter('entry');
        }

        if ($request->routeIs('admin.*')) {
            abort_if($request->user() === null, 404);
        }

        return $next($request);
    }
}
