<?php

namespace App\Services;

use App\Jobs\DispatchMemberWebhook;
use App\Models\ApiCredential;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class WebhookService
{
    private const BACKOFF = [1, 5, 15, 60, 360, 360, 360];

    public function schedule(Transaction $order): void
    {
        $url = $this->credential($order)?->webhook_url;
        if (! $url) {
            return;
        }
        $event = Uuid::uuid5(Uuid::NAMESPACE_URL, 'sakustok:transaction:'.$order->trx_id.':final')->toString();
        if (DB::table('webhook_deliveries')->where('transaction_id', $order->id)->where('event_id', $event)->exists()) {
            return;
        }
        $this->enqueue($order->id, $url, $event, 1, 0, $this->snapshot($order, $event));
    }

    /**
     * Event pembaruan untuk transaksi final (misalnya SN dilepas dua admin). ID event berasal dari
     * ID persetujuan, sehingga pengulangan tidak membuat event baru. Event ini berdiri sendiri:
     * penerimaan event final sebelumnya tidak menggantikannya.
     */
    public function scheduleUpdate(Transaction $order, string $eventId): void
    {
        $url = $this->credential($order)?->webhook_url;
        if (! $url || DB::table('webhook_deliveries')->where('transaction_id', $order->id)->where('event_id', $eventId)->exists()) {
            return;
        }
        $this->enqueue($order->id, $url, $eventId, 1, 0, $this->snapshot($order, $eventId));
    }

    /**
     * Isi event dibekukan saat event dibuat, terenkripsi, dan sama untuk seluruh percobaannya.
     * Event final yang dikirim ulang sesudah SN dilepas tetap membawa isi event final. Snapshot terikat
     * ke transaksi dan event, sehingga isi yang dipindah ke baris lain tidak pernah terkirim.
     */
    private function snapshot(Transaction $order, string $event): string
    {
        return Crypt::encryptString(json_encode([
            'transaction' => $order->id, 'event' => $event,
            'body' => json_encode(['data' => $order->refresh()->memberData()], JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR));
    }

    private function body(object $delivery, Transaction $order): string
    {
        if ($delivery->payload === null) {
            // Baris yang dibuat sebelum snapshot ada memakai data transaksi saat ini.
            return json_encode(['data' => $order->memberData()], JSON_THROW_ON_ERROR);
        }
        $snapshot = json_decode(Crypt::decryptString($delivery->payload), true);
        if (($snapshot['transaction'] ?? null) !== $order->id || ($snapshot['event'] ?? null) !== $delivery->event_id || ! is_string($snapshot['body'] ?? null)) {
            throw new DecryptException('Snapshot webhook bukan milik event ini.');
        }

        return $snapshot['body'];
    }

    private function credential(Transaction $order): ?ApiCredential
    {
        if ($order->mode !== 'production' || $order->environment !== TradingMode::current()
            || ($order->environment !== 'live' && ! app()->runningUnitTests())) {
            return null;
        }

        // M2.1 option A: revocation blocks new API calls, not previously accepted orders.
        return ApiCredential::where('user_id', $order->user_id)->where('mode', $order->mode)->first();
    }

    private function enqueue(int $orderId, string $url, string $event, int $attempt, int $minutes, ?string $payload): int
    {
        $due = now()->addMinutes($minutes);
        $id = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $orderId, 'url' => $url, 'event_id' => $event, 'attempt' => $attempt,
            'payload' => $payload, 'next_retry_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->delay($due)->afterCommit();

        return $id;
    }

    /**
     * Baris satu event dari seluruh baris transaksi. Baris lama tanpa event_id milik event pertama.
     * Tidak ada keputusan kirim atau kirim ulang yang boleh memakai baris event lain.
     */
    private static function eventRows(Collection $rows, object $delivery): Collection
    {
        $first = $rows->sortBy('id')->whereNotNull('event_id')->first()?->event_id;
        $event = fn ($row) => $row->event_id ?? $first;

        return $rows->filter(fn ($row) => $event($row) === $event($delivery))->sortBy('attempt')->values();
    }

    private static function received(object $row): bool
    {
        return $row->delivered_at !== null || ($row->http_status >= 200 && $row->http_status < 300);
    }

    // Reservasi antrean bukan bukti pengirim mati.
    private function claim(int $id): ?object
    {
        return DB::transaction(function () use ($id) {
            $orderId = DB::table('webhook_deliveries')->where('id', $id)->value('transaction_id');
            if (! $orderId) {
                return null;
            }
            $all = DB::table('webhook_deliveries')->where('transaction_id', $orderId)
                ->orderBy('attempt')->lockForUpdate()->get();
            $delivery = $all->firstWhere('id', $id);
            if (! $delivery?->next_retry_at || $delivery->claim_token !== null) {
                return null;
            }
            $attempts = self::eventRows($all, $delivery);
            $row = DB::table('webhook_deliveries')->where('id', $id)->whereNull('claim_token');
            if ($attempts->contains(self::received(...))) {
                $row->update(['outcome' => 'superseded', 'next_retry_at' => null, 'updated_at' => now()]);

                return null;
            }
            if ($attempts->contains(fn ($item) => $item->claim_token !== null)) {
                return null;
            }
            $delivery->claim_token = (string) Str::uuid();
            $delivery->event_id ??= $attempts->whereNotNull('event_id')->first()?->event_id ?? (string) Str::uuid();
            $claimed = $row->where('next_retry_at', '<=', now())->update([
                'claim_token' => $delivery->claim_token, 'event_id' => $delivery->event_id, 'updated_at' => now(),
            ]);

            return $claimed === 1 ? $delivery : null;
        }, 3);
    }

    public function deliver(int $id): void
    {
        $delivery = $this->claim($id);
        if (! $delivery) {
            return;
        }
        $order = Transaction::findOrFail($delivery->transaction_id);
        $credential = $this->credential($order);
        if (! $credential || $credential->webhook_url !== $delivery->url) {
            $this->finish($delivery, 'cancelled');

            return;
        }
        try {
            $body = $this->body($delivery, $order);
        } catch (DecryptException) {
            // Isi event berubah atau kuncinya hilang. Jangan mengirim data yang tidak dapat diverifikasi.
            $this->finish($delivery, 'snapshot_invalid');

            return;
        }
        $host = parse_url($delivery->url, PHP_URL_HOST);
        if (app()->runningUnitTests()) {
            Http::preventStrayRequests();
        }
        $ip = app()->runningUnitTests() ? $host : gethostbyname($host);
        // Pin alamat publik yang telah diperiksa agar DNS tidak bisa mengarah ulang ke jaringan privat.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            $this->finish($delivery, 'blocked');

            return;
        }
        // Sinyal tambahan selama POST. Ketiadaan kunci tidak pernah membuktikan proses sudah mati.
        $sending = Cache::lock('webhook:posting:'.$id.':'.hash('sha256', $delivery->claim_token), 30);
        if (! $sending->get()) {
            throw new H2hException('24', 'Pengirim webhook masih aktif.', 409);
        }
        try {
            // Mulai titik ini, crash harus diperlakukan sebagai hasil yang tidak diketahui.
            if (! DB::table('webhook_deliveries')->where('id', $id)->where('claim_token', $delivery->claim_token)
                ->whereNull('post_started_at')->update(['post_started_at' => now(), 'updated_at' => now()])) {
                return;
            }
            // ID pengiriman pertama monotonik dan stabil selama seluruh percobaan satu event.
            $sequence = DB::table('webhook_deliveries')->where('transaction_id', $order->id)
                ->where('event_id', $delivery->event_id)->min('id');
            $signed = 'v2.'.$delivery->event_id.'.transaction.updated.'.$sequence.'.'.$body;
            try {
                $status = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                    ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["$host:443:$ip"]]])
                    ->withHeaders([
                        'X-SakuStok-Event' => 'transaction.updated',
                        'X-SakuStok-Event-Id' => $delivery->event_id,
                        'X-SakuStok-Version' => 'v2',
                        'X-SakuStok-Sequence' => (string) $sequence,
                        'X-SakuStok-Signature-V2' => hash_hmac('sha256', $signed, $credential->secret),
                        'X-SakuStok-Signature' => hash_hmac('sha256', $body, $credential->secret),
                    ])->withBody($body, 'application/json')->post($delivery->url)->status();
            } catch (ConnectionException) {
                $this->finish($delivery, 'unknown');

                return;
            }
            $this->finish($delivery, $status >= 200 && $status < 300 ? 'delivered' : 'failed', $status);
        } finally {
            $sending->release();
        }
    }

    private function finish(object $delivery, string $outcome, ?int $status = null): bool
    {
        return DB::transaction(function () use ($delivery, $outcome, $status) {
            $ok = in_array($outcome, ['delivered', 'confirmed'], true);
            $changed = DB::table('webhook_deliveries')->where('id', $delivery->id)
                ->where('claim_token', $delivery->claim_token)->whereNotNull('next_retry_at')
                ->update(['http_status' => $status, 'delivered_at' => $ok ? now() : null, 'next_retry_at' => null,
                    'claim_token' => null, 'outcome' => $outcome, 'updated_at' => now()]);
            $delay = self::BACKOFF[$delivery->attempt - 1] ?? null;
            if ($changed && ! $ok && ! in_array($outcome, ['cancelled', 'snapshot_invalid'], true) && $delay !== null) {
                $this->enqueue($delivery->transaction_id, $delivery->url, $delivery->event_id, $delivery->attempt + 1, $delay, $delivery->payload);
            }

            return $changed === 1;
        }, 3);
    }

    /**
     * Majukan jadwal milik member. Pemulihan klaim hanya lewat recoverStopped.
     */
    public function resend(int $id, int $userId): bool
    {
        return DB::transaction(function () use ($id, $userId) {
            // Hanya permintaan manual. Penjadwalan otomatis pesanan lama tetap berjalan.
            ActiveAccount::lock($userId);
            $orderId = DB::table('webhook_deliveries')->join('transactions', 'transactions.id', '=', 'webhook_deliveries.transaction_id')
                ->where('webhook_deliveries.id', $id)->where('transactions.user_id', $userId)
                ->value('transaction_id');
            if (! $orderId) {
                return false;
            }
            // Kunci dalam urutan yang sama seperti claim(). Hanya majukan jadwal yang masih di masa depan.
            $all = DB::table('webhook_deliveries')->where('transaction_id', $orderId)
                ->orderBy('attempt')->lockForUpdate()->get();
            $delivery = $all->firstWhere('id', $id);
            // Hanya percobaan event yang sama yang menentukan. Event lain tidak menghalangi dan tidak ikut dikirim.
            $attempts = $delivery ? self::eventRows($all, $delivery) : $all;
            if (! $delivery || $attempts->last()->id !== $id || $delivery->post_started_at || $delivery->outcome
                || ! $delivery->next_retry_at || $delivery->next_retry_at <= now()->toDateTimeString()
                || $attempts->contains(fn ($row) => $row->claim_token !== null || self::received($row)
                    || ($row->id !== $id && $row->next_retry_at !== null))) {
                return false;
            }
            $updated = DB::table('webhook_deliveries')->where('id', $id)->whereNull('claim_token')
                ->whereNull('post_started_at')->where('next_retry_at', '>', now())
                ->update(['next_retry_at' => now(), 'updated_at' => now()]);
            if ($updated !== 1) {
                return false;
            }
            DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->afterCommit();
            DB::table('audit_logs')->insert([
                'action' => 'webhook.manual_resend', 'subject_type' => 'webhook_delivery', 'subject_id' => $id,
                'after' => json_encode(['user_id' => $userId], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return true;
        }, 3);
    }

    /**
     * Kirim ulang satu event oleh admin, dengan event_id dan isi yang sama. Percobaan terjadwal
     * dimajukan. Percobaan terakhir yang sudah gagal mendapat percobaan baru, juga setelah jadwal
     * otomatis habis. Event yang sudah diterima atau sedang dikirim ditolak. Event lain tidak disentuh.
     */
    public function resendEvent(User $admin, Transaction $order, string $eventId, string $reason, string $requestId): void
    {
        DB::transaction(function () use ($admin, $order, $eventId, $reason, $requestId) {
            $actor = ActiveAccount::lock($admin->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $all = DB::table('webhook_deliveries')->where('transaction_id', $order->id)
                ->orderBy('attempt')->lockForUpdate()->get();
            if (DB::table('audit_logs')->where('request_id', $requestId)->exists()) {
                throw new H2hException('24', 'Kirim ulang ini sudah diproses. Muat ulang halaman.', 409);
            }
            $first = $all->firstWhere('event_id', $eventId);
            if (! $first) {
                throw new H2hException('22', 'Event webhook tidak ditemukan pada transaksi ini.', 404);
            }
            $attempts = self::eventRows($all, $first);
            if ($attempts->contains(self::received(...))) {
                throw new H2hException('22', 'Event ini sudah diterima reseller. Tidak dikirim ulang.');
            }
            if ($attempts->contains(fn ($row) => $row->claim_token !== null)) {
                throw new H2hException('22', 'Event ini sedang dikirim. Tunggu hasilnya.');
            }
            // Reseller bisa memperbaiki endpoint dengan URL baru.
            $url = $this->credential(Transaction::findOrFail($order->id))?->webhook_url;
            if (! $url) {
                throw new H2hException('22', 'Member belum memiliki URL webhook aktif.');
            }
            $last = $attempts->last();
            if ($last->outcome === 'snapshot_invalid') {
                try {
                    $this->body($last, $order);
                } catch (DecryptException) {
                    throw new H2hException('24', 'Snapshot belum dapat diverifikasi. Periksa kunci lama sebelum mengirim ulang.', 409);
                }
            }
            if ($last->next_retry_at !== null) {
                DB::table('webhook_deliveries')->where('id', $last->id)->update(['next_retry_at' => now(), 'url' => $url, 'updated_at' => now()]);
                DispatchMemberWebhook::dispatch($last->id)->onQueue('webhooks')->afterCommit();
                $id = $last->id;
            } else {
                $id = $this->enqueue($order->id, $url, $eventId, $last->attempt + 1, 0, $last->payload);
            }
            AdminAudit::record($actor, 'webhook.admin_resend', 'webhook_delivery', (int) $id, [],
                ['transaction_id' => $order->id, 'event_id' => $eventId, 'reason' => $reason], $requestId);
        }, 3);
    }

    public function recoverStopped(int $id, string $token, bool $retryUnknown, bool $received, int $actorId, string $otp): void
    {
        $gate = app(TwoFactorGate::class);
        $gate->transaction($actorId, 'webhook', function () use ($id, $token, $retryUnknown, $received, $actorId, $gate, $otp) {
            $actor = ActiveAccount::lock($actorId, exclusive: true);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $gate->consume($actorId, $otp);
            $row = DB::table('webhook_deliveries')->where('id', $id)->where('claim_token', $token)->whereNotNull('next_retry_at');
            $delivery = $row->lockForUpdate()->first();
            if (! $delivery || $delivery->claim_token !== $token) {
                throw new H2hException('24', 'Pemulihan ditolak.', 409);
            }
            if ($delivery->post_started_at !== null) {
                $sending = Cache::lock('webhook:posting:'.$id.':'.hash('sha256', $delivery->claim_token), 30);
                if (! $sending->get()) {
                    throw new H2hException('24', 'Pengirim webhook masih aktif.', 409);
                }
                $sending->release();
                $decision = $received ? 'confirmed' : 'unknown';
                if ($retryUnknown === $received || ! $this->finish($delivery, $decision)) {
                    throw new H2hException('24', 'Pemulihan ditolak.', 409);
                }
            } else {
                if ($retryUnknown || $received) {
                    throw new H2hException('24', 'Pemulihan ditolak.', 409);
                }
                $decision = 'unsent';
                $row->update(['claim_token' => null, 'updated_at' => now()]);
                DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->afterCommit();
            }
            AdminAudit::cli('webhooks:recover', 'webhook.sender_recovered', 'webhook_delivery', $id, $actorId, 'success',
                'interrupted_delivery', ['decision' => $decision, 'sender_state' => 'operator_attestation_only']);
        });
    }
}
