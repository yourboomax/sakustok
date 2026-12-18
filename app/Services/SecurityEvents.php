<?php

namespace App\Services;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SecurityEvents
{
    public function authentication(Login|Failed|Lockout|Logout $event): void
    {
        $type = match (true) {
            $event instanceof Failed => 'login.failed',
            $event instanceof Lockout => 'login.lockout',
            $event instanceof Logout => 'logout',
            default => 'login.success',
        };
        $this->record($type, request()->ip(), $event->user->id ?? null);
    }

    public function response(RequestHandled $event): void
    {
        $request = $event->request;
        $status = $event->response->getStatusCode();
        $type = match (true) {
            $request->is('api/callbacks/tripay') => 'callback.tripay',
            $request->is('api/callbacks/digiflazz') => 'callback.digiflazz',
            $request->is('admin', 'admin/*') && $status === 403 => 'admin.denied',
            $request->is('integrasi') && $request->isMethod('POST') && $status === 200 => 'api.key_issued',
            $status >= 500 => 'http.error',
            default => null,
        };
        if ($type) {
            $this->record($type, $request->ip(), $request->is('api/*') ? null : $request->user()?->id, $status);
        }
    }

    private function record(string $event, ?string $ip, ?int $userId = null, ?int $status = null): void
    {
        try {
            // Daftar kolom eksplisit: event autentikasi dan body callback dapat mengandung rahasia.
            DB::table('security_events')->insert([
                'event' => $event, 'user_id' => $userId, 'ip' => $ip,
                'http_status' => $status, 'created_at' => now(),
            ]);
        } catch (Throwable) {
            Log::warning('Pencatatan kejadian keamanan gagal.', ['event' => $event]);
        }
    }
}
