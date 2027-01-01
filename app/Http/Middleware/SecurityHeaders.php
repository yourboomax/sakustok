<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // Respons bersesi (login, panel, mutasi) tidak boleh disimpan proxy bersama. LiteSpeed
        // mengabaikan Cache-Control aplikasi dan menimpanya dengan s-maxage=10, jadi lapisan
        // proxy harus diberi perintah sendiri.
        $sensitive = $request->routeIs('private.*', 'admin-password.*', 'tripay.sandbox.*', 'admin.*', 'login', 'register', 'password.*', 'two-factor.*', 'verification.*')
            || $request->user() !== null;
        if ($request->routeIs('private.*', 'admin-password.*', 'tripay.sandbox.*', 'deposits.wallet')) {
            $headers->set('Referrer-Policy', 'no-referrer');
            $headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($sensitive) {
            $headers->set('Cache-Control', 'no-store, private');
            // LiteSpeed membaca header ini sendiri; tanpa itu proxy tetap memberi s-maxage pada respons.
            $headers->set('X-LiteSpeed-Cache-Control', 'no-cache');
        }
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        // Alpine mengevaluasi ekspresi lewat Function, jadi 'unsafe-eval' dibutuhkan; skrip inline tetap diblokir.
        $headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-eval' https://challenges.cloudflare.com",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net",
            "font-src 'self' data: https://fonts.bunny.net",
            "img-src 'self' data:",
            "connect-src 'self' https://challenges.cloudflare.com",
            'frame-src https://challenges.cloudflare.com',
            "form-action 'self' https://tripay.co.id https://*.tripay.co.id",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "object-src 'none'",
        ]));
        if ($request->routeIs('tools.authenticator')) {
            $headers->set('Referrer-Policy', 'no-referrer');
            $headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'none'", "script-src 'self'", "style-src 'self'", "font-src 'self'",
                "img-src 'self'", "connect-src 'none'", "form-action 'none'", "frame-ancestors 'none'",
                "base-uri 'none'", "object-src 'none'",
            ]));
        }
        $headers->remove('X-Powered-By');

        return $response;
    }
}
