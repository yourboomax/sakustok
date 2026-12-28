<?php

namespace App\Http\Middleware;

use App\Models\ApiCredential;
use App\Services\H2hException;
use App\Services\TradingMode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthenticateH2h
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $credential = null;
        try {
            $this->limit('ip:'.$request->ip(), 300);
            $digest = hash('sha256', (string) $request->header('X-API-Key'));
            $key = ApiCredential::with('user')->where('api_key_hash', $digest)->first();
            if (! $key || ! in_array($key->mode, ['production', 'sandbox'], true)
                || $key->isRevoked() || $key->user?->role !== 'member' || $key->user->isFrozen() || ! $key->user->hasVerifiedEmail()) {
                throw new H2hException('13', 'Akses API ditolak.', 401);
            }
            $this->limit('key:'.$digest, 120);
            if ($request->routeIs('h2h.services')) {
                $this->limit('services:'.$digest, 10);
            }
            $timestamp = (string) $request->header('X-Timestamp');
            if (! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > 300) {
                throw new H2hException('11', 'Waktu permintaan tidak valid.', 401);
            }
            $body = $request->getContent();
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, $key->secret);
            if (! hash_equals($signature, (string) $request->header('X-Signature'))) {
                throw new H2hException('10', 'Tanda tangan tidak valid.', 401);
            }
            if ($key->mode === 'production' && ! in_array($request->ip(), $key->ip_whitelist ?? [], true)) {
                throw new H2hException('12', 'IP belum terdaftar.', 403);
            }
            // Parameter query tidak tercakup oleh tanda tangan.
            if ($request->query->count() || ($request->isMethod('GET') ? $body !== '' : ! $request->isJson())) {
                throw new H2hException('23', 'Gunakan JSON tanpa parameter URL.');
            }
            $credential = $key;
            // Check the database before any production read, including balance and order replay.
            if ($key->mode === 'production') {
                TradingMode::guard();
            }
            // Rotasi memakai ulang baris yang sama. Jangan tandai kunci baru sebagai terpakai.
            $current = ApiCredential::whereKey($credential->id)->where('api_key_hash', $digest)
                ->where('mode', $key->mode)->where('user_id', $key->user_id)->whereNull('revoked_at');
            // Dua permintaan dalam detik yang sama dapat menghasilkan nol baris berubah di MySQL.
            if ($current->update(['last_used_at' => now()]) === 0 && ! $current->useWritePdo()->exists()) {
                throw new H2hException('13', 'Akses API ditolak.', 401);
            }
            // SELECT terpisah agar UPDATE kredensial tidak mengambil kunci akun dalam urutan terbalik.
            // Reservasi tetap memeriksa peran di bawah kunci akun melalui TransactionService.
            if (! $key->user()->useWritePdo()->where('role', 'member')->exists()) {
                throw new H2hException('13', 'Akses API ditolak.', 401);
            }
            $request->setUserResolver(fn () => $key->user);
            $request->attributes->set('mode', $key->mode);
            $request->attributes->set('api_key_hash', $digest);
            $response = $next($request);
        } catch (H2hException $exception) {
            $response = response()->json(['success' => false, 'code' => $exception->reason, 'message' => $exception->getMessage()], $exception->http);
        } catch (ValidationException) {
            $response = response()->json(['success' => false, 'code' => '23', 'message' => 'Data permintaan tidak valid.'], 422);
        } catch (Throwable $exception) {
            report($exception);
            $response = response()->json(['success' => false, 'code' => '99', 'message' => 'Periksa status dengan ref_id yang sama.'], 500);
        }
        // Daftar layanan berukuran beberapa MB. Kode hasilnya cukup dari status, tanpa membaca ulang isinya.
        $data = strlen((string) $response->getContent()) > 262144 && $response->getStatusCode() === 200 ? ['code' => '00'] : json_decode($response->getContent(), true);
        DB::table('api_logs')->insert([
            'user_id' => $credential?->user_id, 'method' => $request->method(), 'path' => $request->route()->uri(),
            'ip' => $request->ip(), 'status_code' => $response->getStatusCode(),
            'request' => json_encode(['mode' => $credential?->mode, 'bytes' => strlen($request->getContent())]),
            'response' => json_encode(['code' => $response->getStatusCode() === 304 ? '00' : ($data['code'] ?? '99'), 'trx_id' => $data['data']['trx_id'] ?? null]),
            'duration_ms' => intdiv(hrtime(true) - $start, 1000000), 'created_at' => now(),
        ]);

        return $response->header('Cache-Control', 'no-store');
    }

    private function limit(string $key, int $maximum): void
    {
        if (RateLimiter::hit('h2h:'.$key, 60) > $maximum) {
            throw new H2hException('29', 'Permintaan terlalu sering.', 429);
        }
    }
}
