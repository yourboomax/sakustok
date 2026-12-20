<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxies;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

class TrustConfiguredProxies extends TrustProxies
{
    /**
     * Selalu baca daftar proxy dari konfigurasi agar aman dengan config:cache
     * dan tetap menghormati default kosong (tanpa wildcard).
     *
     * @return list<string>
     */
    protected function proxies(): array
    {
        return TrustedProxies::parse(config('security.trusted_proxies'));
    }

    protected function setTrustedProxyIpAddresses(Request $request)
    {
        // Hindari fallback ke config('trustedproxy.proxies') atau default platform wildcard saat konfigurasi kosong.
        $this->setTrustedProxyIpAddressesToSpecificIps($request, $this->proxies());
    }
}
