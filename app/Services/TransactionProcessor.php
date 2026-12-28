<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\SupplierProduct;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\DigiflazzSendLock;
use App\Services\Suppliers\GuardedDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SerialNumber;
use App\Services\Suppliers\SharedCatalog;
use App\Services\Suppliers\SupplierDriver;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\TracksOrders;
use App\Support\SocialInput;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionProcessor
{
    /** Pembeli menerima kode, bukan isi ulang langsung. Sukses tanpa kode belum selesai bagi pembeli. */
    private const CODE_CATEGORIES = ['pln', 'voucher'];

    public function __construct(private WalletService $wallet, private SupplierDriver $driver, private WebhookService $webhooks) {}

    public function process(int $id, ?int $checkAttemptId = null): void
    {
        if ($this->track($id)) {
            return;
        }
        $token = (string) Str::ulid();
        $attempt = DB::transaction(function () use ($id, $checkAttemptId, $token) {
            $order = Transaction::lockForUpdate()->find($id);
            if (! $order || $order->status !== 'pending' || $order->send_token !== null) {
                return null;
            }
            if ($order->environment === 'live' && $order->attempts()->exists() && ! $this->sameBuyer($order)) {
                $order->update(['needs_review' => true]);

                return null;
            }
            if (! AttemptEvidence::debitMatches($order)) {
                $order->update(['needs_review' => true]);

                return null;
            }
            $attempt = $this->selectLocked($order, $checkAttemptId);
            if ($attempt) {
                // Izin dan pemilihan upaya harus terlihat bersamaan oleh callback dan poller.
                $order->update(['send_token' => $token, 'buyer_hash' => $order->environment === 'live' ? $this->buyerHash() : null]);
            }

            return $attempt;
        }, 3);
        if (! $attempt) {
            return;
        }

        // Callback dapat menyimpan bukti selama HTTP, tetapi hanya pemegang izin boleh menyelesaikan pesanan.
        // $send hanya terisi bila proses ini memenangkan izin I/O: 'first' (klaim reserved -> started)
        // atau 'check' (cek ulang referensi yang sudah diakui pemasok).
        $raw = null;
        $send = null;
        $lock = null;
        try {
            $order = Transaction::findOrFail($id);
            if ($order->send_token === $token && $order->status === 'pending' && $attempt->refresh()->result === 'pending'
                && $this->sameBuyer($order) && AttemptEvidence::debitMatches($order) && ! AttemptEvidence::hasConflict($order)) {
                $driver = match (true) {
                    $order->mode === 'sandbox' => app(MockDriver::class),
                    AttemptEvidence::tracked($attempt) => SupplierRegistry::driver($attempt->request['supplier']),
                    default => $this->driver,
                };
                // Worker bisa terhenti sesudah komit pemilihan. Periksa lagi tepat sebelum I/O.
                // Keputusan akhir tetap di canSend(), di bawah kunci sesi, sesudah menunggu kunci.
                if ($this->withinWindow($order, $checkAttemptId) && $driver instanceof GuardedDriver) {
                    $lock = new DigiflazzSendLock;
                    $raw = $driver->sendGuarded(self::payload($order, $attempt), $id, $lock,
                        function () use ($order, $attempt, $token, $checkAttemptId, &$send) {
                            $send = $this->canSend($order, $attempt, $token, $checkAttemptId);

                            return $send !== null;
                        });
                } elseif ($this->withinWindow($order, $checkAttemptId) && ($send = $this->claimSend($order, $attempt)) !== null) {
                    $raw = $driver->transact($attempt->request);
                }
            }
        } finally {
            $this->receive($attempt, $raw, $token, $send, $lock);
        }
    }

    /**
     * Baca status upaya yang mungkin sudah diterima VIP atau Omnisaku. True berarti upaya ini tidak
     * boleh masuk jalur kirim, juga saat statusnya belum dapat dibaca.
     *
     * Kegagalan membaca bukan bukti apa pun, jadi tidak dicatat dan tidak mengubah pesanan. Status
     * yang sama hanya dicatat sekali agar jurnal bukti tidak tumbuh setiap menit. Pesanan sukses yang
     * kodenya belum tiba tetap dibaca sampai kodenya ada.
     */
    private function track(int $id): bool
    {
        $attempt = TransactionAttempt::query()->useWritePdo()->where('transaction_id', $id)->latest('id')->first();
        if (! $attempt || ! in_array($attempt->result, ['pending', 'success'], true) || ! AttemptEvidence::tracked($attempt)
            || $attempt->send_state === AttemptEvidence::RESERVED) {
            return false;
        }
        $order = Transaction::query()->useWritePdo()->findOrFail($id);
        $driver = SupplierRegistry::driver($attempt->request['supplier']);
        $open = $attempt->result === 'pending' ? $order->status === 'pending' : self::awaitsSerial($order, $attempt) || self::awaitsReturn($order, $attempt);
        if (AttemptEvidence::gradual($attempt) && (! $this->sameBuyer($order) || ! AttemptEvidence::validRequest($order, $attempt))) {
            $order->update(['needs_review' => true]);

            return true;
        }
        if (! $open || $order->send_token !== null || $order->environment !== TradingMode::guard()
            || $order->created_at->lte(now()->subDays(89)) || ! $driver instanceof TracksOrders) {
            return true;
        }
        $raw = $driver->status($attempt->request, $attempt->raw_response ?? []);
        if ($raw === ['error' => 'not_found'] && $driver instanceof OmnisakuDriver) {
            $this->resend($id, $attempt, $driver);

            return true;
        }
        $this->acceptStatus($attempt, $raw);

        return true;
    }

    /** Notifikasi hanya membangunkan pembacaan status. Bahkan not_found tidak boleh memicu POST pesanan. */
    public function refreshPartnerOrder(string $reference): bool
    {
        $attempt = TransactionAttempt::query()->useWritePdo()->where('supplier_ref_id', $reference)->first();
        if (! $attempt || $attempt->supplier_ref_id !== $reference || ($attempt->request['supplier'] ?? null) !== SupplierRegistry::OMNISAKU
            || $attempt->send_state === AttemptEvidence::UNSENT) {
            return true;
        }
        $order = Transaction::query()->useWritePdo()->findOrFail($attempt->transaction_id);
        if ($order->mode !== 'production' || $order->environment !== 'live' || $order->created_at->lte(now()->subDays(89))) {
            return true;
        }
        if (TradingMode::guard() !== 'live' || ! $this->sameBuyer($order) || $order->send_token !== null
            || $attempt->send_state !== AttemptEvidence::STARTED || ! AttemptEvidence::validRequest($order, $attempt)) {
            return false;
        }
        $driver = SupplierRegistry::driver(SupplierRegistry::OMNISAKU);
        $raw = $driver->status($attempt->request, $attempt->raw_response ?? []);
        $known = $attempt->raw_response['provider_ref'] ?? null;
        if ($known !== null && $known !== ($raw['provider_ref'] ?? null)) {
            return false;
        }

        return $this->acceptStatus($attempt, $raw);
    }

    private function acceptStatus(TransactionAttempt $attempt, array $raw): bool
    {
        if (isset($raw['error']) || ($rows = SupplierEvidence::rows($attempt->transaction_id)) === null) {
            return false;
        }
        $last = null;
        foreach ($rows as $row) {
            $last = (int) $row->transaction_attempt_id === $attempt->id ? $row->data : $last;
        }
        if ($last === null || IntegrityKey::encode($last) !== IntegrityKey::encode($raw)) {
            $this->receive($attempt, $raw, evidence: ['source' => 'check']);
        }

        return true;
    }

    /**
     * Kontrak Omnisaku menjamin satu pesanan per referensi, jadi kiriman yang hilang boleh diulang
     * dengan isi yang sama. VIP tidak memberi jaminan itu. Izin, kunci dan pemeriksaannya sama dengan
     * kiriman pertama, sehingga pengulangan tidak pernah bersamaan dengan keputusan admin atau refund.
     */
    private function resend(int $id, TransactionAttempt $attempt, OmnisakuDriver $driver): void
    {
        $token = (string) Str::ulid();
        $claimed = DB::transaction(function () use ($id, $attempt, $token) {
            $order = Transaction::lockForUpdate()->findOrFail($id);
            if ($order->send_token !== null || ! $this->resendable($order, $attempt->refresh())) {
                return false;
            }
            $order->update(['send_token' => $token]);

            return true;
        }, 3);
        if (! $claimed) {
            return;
        }
        $raw = null;
        $lock = new DigiflazzSendLock;
        try {
            $raw = $driver->resendGuarded(self::payload(Transaction::findOrFail($id), $attempt), $id, $lock, function () use ($id, $attempt, $token) {
                $order = Transaction::query()->useWritePdo()->findOrFail($id);

                return $order->send_token === $token && $this->resendable($order, $attempt->refresh());
            });
        } finally {
            $this->receive($attempt, $raw, $token, 'check', $lock);
        }
    }

    private static function payload(Transaction $order, TransactionAttempt $attempt): array
    {
        if (! AttemptEvidence::gradual($attempt) || $order->extra_data === null) {
            return $attempt->request;
        }

        return [...$attempt->request, 'extra_data' => $order->extra_data];
    }

    /** Omnisaku belum pernah menjawab dengan referensi ini, dan seluruh bukti lokal masih mengizinkan kiriman. */
    private function resendable(Transaction $order, TransactionAttempt $attempt): bool
    {
        $rows = SupplierEvidence::rows($order->id);

        return $order->status === 'pending' && $attempt->result === 'pending' && $attempt->send_state === AttemptEvidence::STARTED
            && $this->withinWindow($order, null) && AttemptEvidence::validRequest($order, $attempt) && $this->sameBuyer($order)
            && AttemptEvidence::debitMatches($order) && ! AttemptEvidence::hasConflict($order)
            && $rows !== null && ! in_array($attempt->id, array_map(fn ($row) => (int) $row->transaction_attempt_id, $rows), true);
    }

    // Jendela kirim baru 15 menit. Cek ulang referensi yang diakui pemasok berlaku sampai 89 hari.
    private function withinWindow(Transaction $order, ?int $checkAttemptId): bool
    {
        return $checkAttemptId ? $order->created_at->gt(now()->subDays(89))
            : $order->created_at->gte(now()->subMinutes(15));
    }

    /**
     * ID upaya gagal terakhir bila pesanan menunggu failover, selain itu null.
     * Hanya petunjuk untuk ProcessTransaction. process() tetap memeriksa ulang di bawah kunci baris.
     */
    public function failoverReady(int $id): ?int
    {
        $order = Transaction::query()->useWritePdo()->whereKey($id)->first(['id', 'status', 'send_token']);
        if (! $order || $order->status !== 'pending' || $order->send_token !== null) {
            return null;
        }
        $attempt = TransactionAttempt::query()->useWritePdo()->where('transaction_id', $id)
            ->latest('id')->first(['id', 'result']);

        return $attempt?->result === 'failed' ? $attempt->id : null;
    }

    // Dipanggil di bawah kunci sesi yang juga wajib diambil callback sebelum menulis.
    // Batas waktu dievaluasi ulang di sini, sesudah kunci diperoleh, bukan saat pemilihan.
    private function canSend(Transaction $order, TransactionAttempt $attempt, string $token, ?int $checkAttemptId): ?string
    {
        $order->refresh();
        $attempt->refresh();

        return $order->send_token === $token && $order->status === 'pending'
            && $attempt->result === 'pending' && $this->sameBuyer($order) && AttemptEvidence::debitMatches($order)
            && ! AttemptEvidence::hasConflict($order) && $this->withinWindow($order, $checkAttemptId)
            // Klaim terakhir, tepat sebelum I/O. Sesudah titik ini upaya dianggap mungkin terkirim.
            ? $this->claimSend($order, $attempt) : null;
    }

    /**
     * Izin I/O untuk satu upaya. Mengembalikan 'first', 'check' atau null (dilarang).
     *
     * first: klaim atomik reserved -> started pada baris upaya, dikomit sebelum HTTP dimulai.
     * Pemulihan memakai klaim lawan reserved -> unsent pada baris yang sama, sehingga tepat satu
     * pihak menang: upaya terkirim, atau upaya terbukti tidak pernah dikirim.
     *
     * check: upaya yang sudah mungkin terkirim (started, atau data lama tanpa status) hanya boleh
     * dikirim ulang dengan referensi sama bila pemasok sudah mengakui referensi itu (rc 03).
     * Timeout atau respons hilang bukan bukti permintaan belum sampai, jadi tidak dikirim ulang.
     */
    private function claimSend(Transaction $order, TransactionAttempt $attempt): ?string
    {
        if ($attempt->send_state === AttemptEvidence::UNSENT) {
            return null;
        }
        if ($attempt->send_state !== AttemptEvidence::RESERVED) {
            // VIP dan Omnisaku dibaca statusnya oleh track(). Mengirim ulang di sini berarti pesanan kedua.
            if (AttemptEvidence::tracked($attempt)) {
                return null;
            }

            return AttemptEvidence::verified($order, $attempt, 'acknowledged') ? 'check' : null;
        }
        if (! AttemptEvidence::validRequest($order, $attempt) || ! AttemptEvidence::pristineReservation($order, $attempt)) {
            $order->update(['needs_review' => true]);

            return null;
        }
        $claimed = TransactionAttempt::query()->toBase()->where('id', $attempt->id)
            ->where('send_state', AttemptEvidence::RESERVED)->update(['send_state' => AttemptEvidence::STARTED]) === 1;
        $attempt->send_state = $claimed ? AttemptEvidence::STARTED : $attempt->send_state;
        $attempt->syncOriginalAttribute('send_state');

        return $claimed ? 'first' : null;
    }

    private function buyerHash(): string
    {
        return SupplierRegistry::primary() === SupplierRegistry::OMNISAKU ? SupplierRegistry::account(SupplierRegistry::OMNISAKU)
            : hash('sha256', (string) config('h2h.username'));
    }

    private function sameBuyer(Transaction $order): bool
    {
        return $order->environment !== 'live' || $order->buyer_hash === $this->buyerHash();
    }

    private function selectLocked(Transaction $order, ?int $checkAttemptId): ?TransactionAttempt
    {
        if ($this->recoverLocked($order)) {
            if ($checkAttemptId && ($confirmed = $this->confirmedPending($order)) && $confirmed->id === $checkAttemptId
                && TradingMode::transportReady() && TradingMode::guard() === $order->environment) {
                return $confirmed;
            }

            return null;
        }
        if ($checkAttemptId) {
            return null;
        }
        if ($order->mode !== 'sandbox' && (! TradingMode::transportReady() || TradingMode::guard() !== $order->environment)) {
            throw new H2hException('99', 'Mode transaksi berubah.', 503);
        }
        $attempts = $order->attempts()->oldest('id')->get();
        $pending = $attempts->last()?->result === 'pending' ? $attempts->pop() : null;
        if (AttemptEvidence::hasConflict($order) || ! AttemptEvidence::allFailed($order, $attempts)
            || ($pending && (! AttemptEvidence::validRequest($order, $pending) || $pending->request['max_price'] !== $order->cost))) {
            $order->update(['needs_review' => true]);

            return null;
        }
        if ($pending) {
            if ($pending->updated_at->gt(now()->subMinute())) {
                return null;
            }
            // Kirim ulang otomatis hanya untuk upaya yang terbukti belum pernah dikirim, atau cek
            // ulang referensi yang sudah diakui pemasok. Hasil ambigu lain menunggu callback.
            if (($pending->send_state === AttemptEvidence::RESERVED && $pending->raw_response === null)
                || ($pending->send_state !== AttemptEvidence::UNSENT && AttemptEvidence::verified($order, $pending, 'acknowledged'))) {
                return $pending;
            }
            $order->update(['needs_review' => true]);

            return null;
        }
        $seller = SupplierProduct::available()->where('product_id', $order->product_id)
            ->where('supplier', $order->mode === 'sandbox' ? '=' : '!=', 'sandbox')
            // FK menjadi NULL bila seller dihapus. NULL dalam NOT IN menolak semua cadangan.
            ->whereNotIn('id', $attempts->pluck('supplier_product_id')->filter())
            ->where('cost', '<=', $order->service_snapshot['ceiling'] ?? $order->max_cost)->get()
            // Modal layanan per 1.000 adalah harga satuan, sedangkan batas pesanan adalah nilai totalnya.
            ->first(fn (SupplierProduct $seller) => H2hPricing::line($seller->cost, $order->quantity) <= $order->max_cost
                && SocialInput::eligible($order, $seller));
        if (! $seller) {
            $this->finish($order, 'failed');

            return null;
        }
        $order->update(['supplier_product_id' => $seller->id, 'cost' => H2hPricing::line($seller->cost, $order->quantity)]);
        $tracked = in_array($seller->supplier, SupplierRegistry::TRACKED, true);
        $ref = ($tracked || SharedCatalog::enabled() ? 'SKS-' : 'S').Str::ulid();

        return $order->attempts()->create([
            'supplier_product_id' => $seller->id, 'supplier_ref_id' => $ref, 'result' => 'pending', 'send_state' => AttemptEvidence::RESERVED,
            'request' => ['ref_id' => $ref, 'customer_no' => $order->destination.$order->zone,
                'buyer_sku_code' => $seller->buyer_sku_code, 'max_price' => $order->cost,
                // Digiflazz menerima payload ini apa adanya, jadi kolom tambahan hanya untuk pemasok lain.
                ...($tracked ? ['supplier' => $seller->supplier, 'destination' => $order->destination, 'zone' => $order->zone,
                    'account' => SupplierRegistry::account($seller->supplier),
                    ...($order->quantity === null ? [] : ['quantity' => $order->quantity]),
                    ...($order->extra_data === null ? [] : ['extra_hash' => AttemptEvidence::extraHash($order)]),
                    ...($seller->terms === null ? [] : ['terms' => array_intersect_key($seller->terms, array_flip(['type', 'region', 'input_version']))])] : [])],
        ]);
    }

    /**
     * Callback bertanda tangan. $body adalah byte badan permintaan yang sudah diverifikasi HMAC,
     * disimpan apa adanya sebagai bukti. $data berasal dari badan yang sama, tanpa middleware.
     */
    public function callback(array $data, ?string $body = null): void
    {
        $attempt = TransactionAttempt::where('supplier_ref_id', $data['ref_id'])->first();
        $order = $attempt ? Transaction::query()->whereKey($attempt->transaction_id)->first(['id', 'mode', 'environment']) : null;
        // Callback Digiflazz tidak pernah berwenang atas pesanan yang dikirim ke pemasok lain.
        if (! $order || $order->mode !== 'production' || AttemptEvidence::tracked($attempt)) {
            return;
        }
        if ($order->environment !== TradingMode::guard()) {
            // Jangan balas sukses untuk callback yang belum diproses. Pemasok akan mengirim ulang.
            throw new H2hException('99', 'Mode transaksi berbeda. Callback belum diproses.', 503);
        }
        $this->receive($attempt, $data, evidence: ['source' => 'callback', 'body' => $body, 'signature' => 'hmac-sha1:verified']);
    }

    /**
     * @param  ?string  $send  'first' atau 'check' bila respons ini milik pengirim yang memenangkan izin I/O.
     * @param  array{source?: string, body?: ?string, signature?: ?string}  $evidence
     */
    private function receive(
        TransactionAttempt $attempt,
        ?array $raw,
        ?string $token = null,
        ?string $send = null,
        ?DigiflazzSendLock $lock = null,
        array $evidence = [],
    ): void {
        $stale = false;
        $apply = function () use ($attempt, $raw, $token, $send, $lock, $evidence, &$stale) {
            $order = Transaction::lockForUpdate()->findOrFail($attempt->transaction_id);
            $attempt->refresh();
            if ($token !== null) {
                if ($token !== $order->send_token) {
                    // Izin sudah dicabut jalur pemulihan. Pengirim tidak boleh menyelesaikan pesanan,
                    // tetapi respons pemasok tetap bukti dan disimpan lewat jalur callback di bawah.
                    $stale = true;

                    return;
                }
                if ($raw === null && $attempt->result === 'pending' && $attempt->send_state === AttemptEvidence::RESERVED) {
                    // Klaim kirim tidak pernah dimenangkan, jadi belum ada I/O: batas waktu terlewati
                    // saat menunggu kunci, kunci sesi gagal, atau pemeriksaan sebelum kirim menolak.
                    // Lepas izin. Bila jendela 15 menit sudah lewat (jam dibaca ulang di sini),
                    // pemulihan memindahkan reserved -> unsent secara atomik lalu mengembalikan dana.
                    // Bila belum, upaya tetap reserved dan dicoba ulang poller dengan referensi sama.
                    $order->update(['send_token' => null]);
                    $this->recoverLocked($order);

                    return;
                }
            }

            $source = $evidence['source'] ?? ($token === null ? 'callback' : ($send === 'check' ? 'check' : 'send'));
            $record = fn (string $class) => is_array($raw) && ! isset($raw['error'])
                ? SupplierEvidence::record($order, $attempt, $source, $evidence['body'] ?? $raw, $class, $evidence['signature'] ?? null)
                : null;
            if ($token === null && in_array($source, ['callback', 'stale_first', 'stale_check'], true)) {
                // Callback tidak boleh memfinalkan pesanan dari akun pemasok lain atau pesanan sangat lama.
                $blocked = ! $this->sameBuyer($order) ? 'buyer_mismatch'
                    : ($order->created_at->lte(now()->subDays(89)) ? 'expired' : null);
                if ($blocked) {
                    $record($blocked);
                    $order->update(['needs_review' => true]);
                    DB::table('audit_logs')->insert([
                        'action' => 'transaction.callback_held', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                        'after' => json_encode(['attempt' => $attempt->id, 'reason' => $blocked], JSON_THROW_ON_ERROR), 'created_at' => now(),
                    ]);

                    return;
                }
            }

            if ($raw !== null) {
                // Penolakan awal hanya untuk respons POST yang benar-benar memenangkan klaim kirim pertama.
                $initialRejection = $send === 'first' && $attempt->raw_response === null
                    && in_array($raw['rc'] ?? null, AttemptEvidence::REJECTED, true);
                $status = AttemptEvidence::result($order, $attempt, $raw, $initialRejection);
                $ack = AttemptEvidence::acknowledged($order, $attempt, $raw);
                $class = $ack ? 'acknowledged' : $status;
                if ($attempt->result !== 'pending' || $order->status !== 'pending') {
                    // Respons nonfinal yang tertinggal tidak membatalkan bukti final.
                    $timeout = ($token !== null && $raw === ['error' => 'network'])
                        || (($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, ['01', '70'], true)
                            && AttemptEvidence::matches($order, $attempt, $raw));
                    // Penolakan sinkron cek ulang hanya menjelaskan POST cek, bukan transaksi asal.
                    $rejectedCheck = $send === 'check'
                        && ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, AttemptEvidence::REJECTED, true)
                        && AttemptEvidence::matches($order, $attempt, $raw);
                    $returnConflict = AttemptEvidence::gradual($attempt) && $status === 'success' && $order->status === 'success'
                        && (($order->refunded_cost > 0 && $order->refunded_cost !== ($raw['refunded_amount'] ?? 0))
                            || $order->cost !== ($raw['price'] ?? null));
                    $serialConflict = false;
                    if ($attempt->result === 'success' && $status === 'success') {
                        foreach (SupplierEvidence::rows($order->id) ?? [] as $prior) {
                            if ((int) $prior->transaction_attempt_id === $attempt->id && $prior->classification === 'success'
                                && isset($prior->data['sn'], $raw['sn']) && $prior->data['sn'] !== $raw['sn']) {
                                $serialConflict = true;
                                break;
                            }
                        }
                        if ($order->status !== 'success' || $order->cost !== self::providerPrice($raw['price'] ?? null)) {
                            $this->holdExcessPrice($order, $attempt, $raw);
                        }
                    }
                    if ($returnConflict || $serialConflict || ($attempt->result !== $status && ! $ack && ! $timeout && ! $rejectedCheck)) {
                        $class = 'conflict';
                        $order->update(['needs_review' => true, 'conflict_at' => $order->conflict_at ?? now()]);
                        DB::table('audit_logs')->insert([
                            'action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                            'after' => json_encode(['attempt' => $attempt->id, 'rejected' => $status]), 'created_at' => now(),
                        ]);
                    }
                    $record($class);
                    if ($class === 'success') {
                        $this->adoptSerial($order, $attempt, $raw);
                        $this->adoptReturn($order, $attempt, $raw);
                    }
                    if ($attempt->trust === SupplierEvidence::TRANSCRIPTION && $status === $attempt->result) {
                        // Konfirmasi susulan disimpan di jurnal. Keputusan dua operator tetap berstatus transkripsi.
                        $order->update(['needs_review' => true]);
                    }
                    if ($token === null) {
                        return;
                    }
                } elseif ($status === 'pending' && ! $ack && AttemptEvidence::acknowledged($order, $attempt, $attempt->raw_response ?? [])) {
                    // Bukti pengakuan 03 tetap di raw_response. Respons ambigu ini masuk riwayat saja.
                    $record($class);
                    $order->update(['needs_review' => true]);
                } else {
                    $record($class);
                    $timestamps = $attempt->timestamps;
                    try {
                        // Eloquent membuang pecahan detik. Jangan mundurkan batas kirim yang dibulatkan ke atas.
                        if ($token === null && $attempt->updated_at?->gt(now())) {
                            $attempt->timestamps = false;
                        }
                        $attempt->update([
                            'raw_response' => $raw, 'result' => $status, 'trust' => is_array($raw) && ! isset($raw['error']) ? SupplierEvidence::VERIFIED : null,
                            'initial_rejection' => $initialRejection && $status === 'failed',
                        ]);
                    } finally {
                        // Laravel memakai ulang instance ini saat retry. Cast tanggal bergantung pada flag ini.
                        $attempt->timestamps = $timestamps;
                    }
                    if ($status === 'pending' && AttemptEvidence::gradual($attempt) && ($raw['provider_status'] ?? null) === 'partial') {
                        $order->update(['delivered_quantity' => $raw['delivered_quantity'], 'message' => 'Terkirim sebagian. Pengembalian dana untuk sisanya sedang ditetapkan.']);
                    }
                }
            }
            if ($token !== null) {
                // Jika sesi hilang selama HTTP tanpa bukti final, tahan token untuk rekonsiliasi.
                if ($lock?->needsReconciliation($attempt->result)) {
                    $order->update(['needs_review' => true]);
                } else {
                    $order->update(['send_token' => null]);
                }
            }
            if ($token !== null && $attempt->result === 'pending') {
                // Jeda dihitung dari akhir I/O, termasuk timeout yang mempertahankan bukti 03.
                $attempt->update(['updated_at' => now()->ceilSecond()]);
            }
            if ($order->send_token === null && $order->status === 'pending') {
                $this->settleLocked($order, $attempt);
            }
        };

        if ($token === null) {
            (new DigiflazzSendLock)->callback($attempt->transaction_id, $apply);
        } else {
            DB::transaction($apply, 3);
        }
        // Respons pengirim yang izinnya sudah dicabut tetap dicatat sebagai bukti, dengan urutan kunci
        // callback (kunci sesi lalu baris). Konteks kirim diteruskan agar penolakan cek ulang (rc 43)
        // tidak dibaca sebagai konflik. Galat jaringan atau respons rusak bukan bukti.
        if ($stale && is_array($raw) && ! isset($raw['error'])) {
            $this->receive($attempt, $raw, send: $send, evidence: ['source' => 'stale_'.($send ?? 'send')]);
        }
    }

    private function settleLocked(Transaction $order, TransactionAttempt $attempt, bool $operator = false): void
    {
        $status = $attempt->result;
        $raw = $attempt->raw_response;
        if (! AttemptEvidence::debitMatches($order)) {
            $order->update(['needs_review' => true]);

            return;
        }
        if ($status === 'pending' || AttemptEvidence::hasConflict($order)) {
            return;
        }
        if ($status === 'failed') {
            if ($this->recoverLocked($order)) {
                return;
            }
            if (! AttemptEvidence::allFailed($order, $order->attempts()->get())) {
                $order->update(['needs_review' => true]);

                return;
            }
            // SKU Development memiliki satu hasil tetap, tanpa perpindahan ke seller lain.
            if ($order->mode === 'sandbox' || in_array($raw['rc'], ['51', '52', '54', '57', '59', '72', '73', '84'], true)) {
                $this->finish($order, 'failed');
            } else {
                ProcessTransaction::dispatch($order->id)->onQueue('transactions')->afterCommit();
            }
        } elseif ($status === 'success') {
            $others = $order->attempts()->where('id', '!=', $attempt->id)->get();
            if (! AttemptEvidence::verified($order, $attempt, 'success') || ! AttemptEvidence::allFailed($order, $others)) {
                $order->update(['needs_review' => true]);

                return;
            }
            $this->applySuccess($order, $attempt, $raw, $operator);
        }
    }

    /**
     * Satu-satunya jalur penerapan bukti sukses pemasok: callback, respons pengirim, cek ulang
     * dan pemulihan pengirim berhenti. SN dan harga hanya diambil dari bukti pemasok tersimpan.
     * SN atau harga yang tidak dapat diverifikasi tidak diperbaiki diam-diam: pesanan tetap sukses,
     * ditandai tinjauan, alasannya diaudit, dan bukti asli tetap di raw_response.
     */
    private function applySuccess(Transaction $order, TransactionAttempt $attempt, array $raw, bool $operator = false): void
    {
        if ($this->holdExcessPrice($order, $attempt, $raw)) {
            return;
        }
        [$sn, $snIssue] = $order->inspectSerial($raw['sn'] ?? null);
        // Produk digital tidak memakai SN, dan VIP tidak memberikannya untuk sebagian top up.
        $snIssue = $snIssue === 'missing' && AttemptEvidence::tracked($attempt) ? null : $snIssue;
        $price = self::providerPrice($raw['price'] ?? null);
        $issues = array_filter([
            'sn' => $snIssue,
            'price' => $price === null ? 'unverified' : ($price > $order->max_cost ? 'above_max_cost' : null),
        ]);
        if ($price !== null) {
            $order->cost = $price;
        }
        // Tinjauan karena ambiguitas (timeout, sesi kirim hilang) dipulihkan oleh bukti final yang
        // bersih. Tanda manual admin, callback yang ditahan dan penyelesaian operator tetap ditinjau.
        $cleared = ! $issues && ! $operator && $order->needs_review && ! $this->heldForReview($order);
        if ($issues) {
            $order->needs_review = true;
        } elseif ($cleared) {
            $order->needs_review = false;
        }
        if ($this->finish($order, 'success', $sn) && ($issues || $cleared)) {
            DB::table('audit_logs')->insert([
                'action' => $issues ? 'transaction.success_review' : 'transaction.review_cleared',
                'subject_type' => 'transaction', 'subject_id' => $order->id,
                'after' => json_encode(['attempt' => $attempt->id, 'issues' => $issues, 'cost' => $order->cost], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    /** Token dan voucher tanpa kode belum berguna bagi pembeli, walaupun pemasok sudah menyatakannya sukses. */
    private static function awaitsSerial(Transaction $order, TransactionAttempt $attempt): bool
    {
        return $order->status === 'success' && $order->sn === null && $attempt->result === 'success' && $attempt->trust === SupplierEvidence::VERIFIED
            && $attempt->approval_id === null && ! AttemptEvidence::digital($attempt) && ! isset($attempt->raw_response['sn'])
            && ($attempt->request['supplier'] ?? null) === SupplierRegistry::OMNISAKU && in_array($order->product?->category?->slug, self::CODE_CATEGORIES, true);
    }

    /**
     * Omnisaku dapat mengirim kode sesudah menyatakan pesanan sukses. Kode itu melewati pemeriksaan yang sama dengan
     * kode yang datang bersama status sukses. Yang tidak lolos tetap ditahan untuk dua admin.
     */
    private function adoptSerial(Transaction $order, TransactionAttempt $attempt, array $raw): void
    {
        if (! self::awaitsSerial($order, $attempt) || AttemptEvidence::hasConflict($order) || $order->cost > $order->max_cost || ! isset($raw['sn'])) {
            return;
        }
        // Bukti terbaru memuat kodenya, sehingga kode yang ditahan dapat dilepas lewat persetujuan dua admin.
        $attempt->update(['raw_response' => $raw]);
        [$sn, $issue] = $order->inspectSerial($raw['sn']);
        if ($sn === null || $issue !== null) {
            $order->update(['needs_review' => true]);

            return;
        }
        $order->update(['sn' => $sn, 'message' => 'Transaksi berhasil.', 'needs_review' => $this->heldForReview($order)]);
        DB::table('audit_logs')->insert([
            'action' => 'transaction.serial_received', 'subject_type' => 'transaction', 'subject_id' => $order->id,
            'after' => json_encode(['attempt' => $attempt->id], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        $this->webhooks->scheduleUpdate($order, (string) Str::uuid());
    }

    /** Sesudah sukses, Omnisaku masih dapat mengembalikan sebagian modal. Dibaca sekali sehari selama tujuh hari sebagai cadangan webhook. */
    private static function awaitsReturn(Transaction $order, TransactionAttempt $attempt): bool
    {
        return $order->status === 'success' && $order->quantity !== null && $order->refunded_cost === 0 && $order->finalized_at !== null
            && $attempt->result === 'success' && $attempt->trust === SupplierEvidence::VERIFIED && $attempt->approval_id === null && AttemptEvidence::gradual($attempt);
    }

    /**
     * Modal yang kembali sesudah pesanan sukses. Status pesanan tidak berubah dan dana member kembali paling banyak sekali.
     * Nominal yang berganti sesudah itu bukan pengembalian kedua, jadi ditinjau manusia.
     */
    private function adoptReturn(Transaction $order, TransactionAttempt $attempt, array $raw): void
    {
        $returned = $raw['refunded_amount'] ?? 0;
        if (! AttemptEvidence::gradual($attempt) || $order->status !== 'success' || $returned === $order->refunded_cost) {
            return;
        }
        if (! self::awaitsReturn($order, $attempt) || $order->cost !== self::providerPrice($raw['price'] ?? null) || ! $this->wallet->returnPartial($order, $returned)) {
            $this->flagReturn($order, $attempt, $returned);

            return;
        }
        $order->refresh()->update(['delivered_quantity' => $raw['delivered_quantity'] ?? null, 'message' => self::partialMessage($order)]);
        DB::table('audit_logs')->insert([
            'action' => 'transaction.partial_refunded', 'subject_type' => 'transaction', 'subject_id' => $order->id,
            'after' => json_encode(['attempt' => $attempt->id, 'cost' => $returned, 'amount' => $order->refunded_amount], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        $this->webhooks->scheduleUpdate($order, (string) Str::uuid());
    }

    private function flagReturn(Transaction $order, TransactionAttempt $attempt, int $returned): void
    {
        $order->update(['needs_review' => true]);
        $audit = ['action' => 'transaction.partial_refund_held', 'subject_type' => 'transaction', 'subject_id' => $order->id];
        if (! DB::table('audit_logs')->useWritePdo()->where($audit)->where('after->cost', $returned)->exists()) {
            DB::table('audit_logs')->insert($audit + ['after' => json_encode(['attempt' => $attempt->id, 'cost' => $returned,
                'recorded' => $order->refunded_cost], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        }
    }

    private static function partialMessage(Transaction $order): string
    {
        return $order->refunded_amount > 0 ? 'Terkirim sebagian. Dana untuk sisanya sudah kembali ke saldo.' : 'Transaksi berhasil.';
    }

    private function holdExcessPrice(Transaction $order, TransactionAttempt $attempt, array $raw): bool
    {
        $price = self::providerPrice($raw['price'] ?? null);
        if ($price === null || $price <= $order->max_cost) {
            return false;
        }
        $order->update(['needs_review' => true]);
        if (! DB::table('audit_logs')->where('subject_type', 'transaction')->where('subject_id', $order->id)
            ->where('action', 'transaction.review_required')->exists()) {
            DB::table('audit_logs')->insert([
                'action' => 'transaction.review_required', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                'after' => json_encode(['attempt' => $attempt->id, 'price' => $price, 'reason' => 'above_max_cost'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }

        return true;
    }

    private function heldForReview(Transaction $order): bool
    {
        return DB::table('audit_logs')->useWritePdo()->where('subject_type', 'transaction')->where('subject_id', $order->id)
            ->whereIn('action', ['transaction.flag', 'transaction.callback_held', 'transaction.conflict', 'transaction.sender_stopped', 'transaction.sender_recovered'])
            ->exists();
    }

    /** Snapshot komersial di bawah kunci pesanan. Hanya catatan berasal dari pengaju. */
    public function excessCost(Transaction $order, string $note): ?array
    {
        if ($order->mode !== 'production' || $order->environment !== 'live' || $order->status !== 'pending'
            || ! $order->needs_review || $order->send_token !== null || $order->sn !== null
            || ! $this->sameBuyer($order) || ! AttemptEvidence::debitMatches($order) || AttemptEvidence::hasConflict($order)) {
            return null;
        }
        $attempts = $order->attempts()->oldest('id')->lockForUpdate()->get();
        $attempt = $attempts->pop();
        $price = self::providerPrice($attempt?->raw_response['price'] ?? null);
        if (! $attempt || $attempt->result !== 'success' || $attempt->send_state !== AttemptEvidence::STARTED
            || $attempt->supplier_product_id !== $order->supplier_product_id || $attempt->approval_id !== null
            || $price === null || $price <= $order->max_cost || ($attempt->request['max_price'] ?? null) !== $order->cost
            || ! AttemptEvidence::allFailed($order, $attempts)) {
            return null;
        }
        $rows = SupplierEvidence::rows($order->id);
        if (! $rows || ! AttemptEvidence::verified($order, $attempt, 'success', $rows)) {
            return null;
        }
        $proof = null;
        foreach ($rows as $row) {
            // Callback dari akun pemasok lain atau terlambat pada upaya mana pun pesanan ini, termasuk
            // yang sudah gagal, dapat berarti pembelian ganda. Biayanya tidak boleh direkonsiliasi.
            if (in_array($row->classification, ['buyer_mismatch', 'expired'], true)) {
                return null;
            }
            if ((int) $row->transaction_attempt_id !== $attempt->id || $row->classification !== 'success') {
                continue;
            }
            // Duplikat identik tidak menggeser referensi asli. Bukti berbeda perlu investigasi.
            if ($row->trust !== SupplierEvidence::VERIFIED || $row->provider_ref !== $attempt->supplier_ref_id
                || IntegrityKey::encode($row->data) !== IntegrityKey::encode($attempt->raw_response)) {
                return null;
            }
            $proof ??= $row;
        }

        return $proof ? [
            'transaction_id' => $order->id, 'member_id' => $order->user_id, 'attempt_id' => $attempt->id,
            'buyer_hash' => $order->buyer_hash, 'supplier_product_id' => $attempt->supplier_product_id,
            'supplier_ref' => $attempt->supplier_ref_id, 'provider_sku' => $attempt->request['buyer_sku_code'],
            'evidence_id' => (int) $proof->id, 'evidence_hash' => $proof->chain_hash, 'source' => $proof->source,
            'received_at' => $proof->received_at, 'estimated_cost' => $order->cost, 'max_cost' => $order->max_cost,
            'actual_cost' => $price, 'sale_price' => $order->price, 'excess' => $price - $order->max_cost,
            'margin' => $order->price - $price, 'loss' => max(0, $price - $order->price), 'note' => $note,
        ] : null;
    }

    public function reconcileExcessCost(Transaction $order, User $checker, int $approvalId): bool
    {
        $grant = ApprovalGrant::consume($approvalId, ApprovalService::EXCESS, $order->id, $checker->id);
        $order = Transaction::lockForUpdate()->findOrFail($order->id);
        $snapshot = $this->excessCost($order, $grant->data['note']);
        if (! $snapshot || IntegrityKey::encode($snapshot) !== IntegrityKey::encode($grant->data)) {
            throw new H2hException('22', 'Bukti atau harga berubah. Rekonsiliasi dibatalkan.');
        }
        $attempt = $order->attempts()->findOrFail($snapshot['attempt_id']);
        [$sn, $issue] = $order->inspectSerial($attempt->raw_response['sn'] ?? null);
        $order->cost = $snapshot['actual_cost'];
        $order->needs_review = $issue !== null || $this->heldForReview($order);
        if (! $this->finish($order, 'success', $sn, $grant)) {
            throw new H2hException('24', 'Pesanan tidak dapat diselesaikan.', 409);
        }
        AdminAudit::record($checker, 'transaction.excess_cost_reconciled', 'transaction', $order->id,
            ['status' => 'pending', 'cost' => $snapshot['estimated_cost']],
            $snapshot + ['status' => 'success', 'approval_id' => $approvalId, 'maker_id' => $grant->maker_id,
                'checker_id' => $checker->id, 'reason' => $grant->reason, 'sn_issue' => $issue]);

        return true;
    }

    // Harga aktual pemasok sebagai integer rupiah positif. Selain itu tidak terverifikasi.
    public static function providerPrice(mixed $price): ?int
    {
        if (is_string($price) && preg_match('/\A[1-9]\d{0,14}\z/', $price)) {
            $price = (int) $price;
        }

        // Batas 15 digit yang sama untuk integer dan string.
        return is_int($price) && $price > 0 && $price <= 999_999_999_999_999 ? $price : null;
    }

    private function finish(Transaction $order, string $status, ?string $sn = null, ?object $costGrant = null): bool
    {
        $values = [
            'status' => $status, 'sn' => $sn, 'finalized_at' => now(), 'cost' => $order->cost,
            'needs_review' => $order->needs_review,
            'message' => $status === 'success' ? 'Transaksi berhasil.' : 'Transaksi gagal.',
        ];
        if ($status === 'success' && ($attempt = $order->attempts()->latest('id')->first())) {
            $values['message'] = match (true) {
                AttemptEvidence::digital($attempt) => 'Transaksi berhasil. Data produk tersedia di detail pesanan.',
                $sn === null && self::awaitsSerial((clone $order)->forceFill(['status' => 'success']), $attempt) => 'Transaksi berhasil. Kode menyusul dan akan tampil di sini.',
                default => $values['message'],
            };
        }
        if ($costGrant && $sn !== null) {
            $values['sn_approval_id'] = $costGrant->id;
            $values['sn_release_hash'] = IntegrityKey::mac('sn.excess.v1', ApprovalGrant::releaseFields($costGrant, $sn));
        }
        if ($status === 'failed' && $order->mode === 'production') {
            if (($reason = AttemptEvidence::refundBlock($order->refresh())) !== null) {
                $this->holdRefund($order, $reason);

                return false;
            }
            // Finalisasi dan pengembalian dana satu operasi di WalletService, dengan pemeriksaan yang sama.
            if (! $this->wallet->failAndRefund($order, $values)) {
                return false;
            }
        } elseif (Transaction::whereKey($order->id)->where('status', 'pending')->whereNull('send_token')->update($values) !== 1) {
            return false;
        }
        if ($status === 'success') {
            MemberLevel::transition($order, manual: false);
            if ($order->quantity !== null) {
                $this->settleQuantity($order->refresh());
            }
        }
        // Update bersyarat di atas tidak memicu event Eloquent.
        AdminNotifications::order($order, $status);
        if ($values['needs_review']) {
            AdminNotifications::order($order, 'review');
        }
        $this->webhooks->schedule($order);

        return true;
    }

    /** Jumlah terkirim dan pengembalian sebagian dicatat bersama perubahan status, sebelum webhook member dijadwalkan. */
    private function settleQuantity(Transaction $order): void
    {
        $attempt = $order->quantity === null ? null : $order->attempts()->latest('id')->first();
        $raw = $attempt?->raw_response;
        if (! AttemptEvidence::gradual($attempt) || $attempt->trust !== SupplierEvidence::VERIFIED || ($raw['status'] ?? null) !== 'Sukses') {
            return;
        }
        $returned = $raw['refunded_amount'] ?? 0;
        if ($returned > 0 && ! $this->wallet->returnPartial($order, $returned)) {
            // Tanpa kredit yang sah, status sukses dan bukti dalam transaksi yang sama juga wajib dibatalkan.
            throw new H2hException('24', 'Pengembalian sebagian belum dapat diverifikasi.', 409);
        }
        $order->refresh()->update(['message' => self::partialMessage($order),
            'delivered_quantity' => $raw['delivered_quantity'] ?? ($returned === 0 ? $order->quantity : null)]);
    }

    // Pesanan tetap pending dan ditinjau. Audit ditulis sekali per alasan agar poller tidak membanjiri log.
    private function holdRefund(Transaction $order, string $reason): void
    {
        $order->update(['needs_review' => true]);
        $after = json_encode(['reason' => $reason], JSON_THROW_ON_ERROR);
        $audit = ['action' => 'transaction.refund_blocked', 'subject_type' => 'transaction', 'subject_id' => $order->id];
        if (! DB::table('audit_logs')->useWritePdo()->where($audit)->where('after->reason', $reason)->exists()) {
            DB::table('audit_logs')->insert($audit + ['after' => $after, 'created_at' => now()]);
        }
    }

    /** Refund manual hanya untuk pesanan gagal yang seluruh syarat buktinya terpenuhi. */
    public function refundable(Transaction $order): bool
    {
        return $order->status === 'failed' && AttemptEvidence::refundBlock($order) === null;
    }

    /**
     * Upaya ambigu yang boleh diselesaikan dengan bukti alternatif dua admin: lewat 15 menit,
     * tanpa izin kirim aktif, upaya terakhir mungkin terkirim (started atau data lama) tanpa
     * hasil final, upaya sebelumnya terbukti gagal, debit cocok dan tanpa konflik.
     */
    private function evidenceTarget(Transaction $order): ?TransactionAttempt
    {
        $attempts = $order->attempts()->oldest('id')->get();
        $attempt = $attempts->pop();
        if (! $attempt || AttemptEvidence::storedResult($order, $attempt) !== 'pending') {
            return null;
        }
        $rows = SupplierEvidence::rows($order->id);
        if ($rows === null) {
            return null;
        }
        foreach ($rows as $row) {
            if ((int) $row->transaction_attempt_id === $attempt->id
                && in_array($row->classification, ['success', 'failed', 'conflict', 'unsent'], true)) {
                return null;
            }
        }

        return $order->mode === 'production' && $order->status === 'pending' && $order->send_token === null
            && $order->created_at->lt(now()->subMinutes(15)) && $attempt && $attempt->result === 'pending'
            && in_array($attempt->send_state, [AttemptEvidence::STARTED, null], true)
            && $this->sameBuyer($order) && AttemptEvidence::debitMatches($order) && ! AttemptEvidence::hasConflict($order)
            && AttemptEvidence::allFailed($order, $attempts) ? $attempt : null;
    }

    /**
     * Payload pengajuan bukti alternatif. Pernyataan admin adalah transkripsi, bukan data pemasok:
     * tidak pernah disimpan sebagai raw_response, tidak memuat SN, dan referensi, tujuan serta SKU
     * wajib cocok dengan upaya. Status selain Sukses atau Gagal ditolak. Kode rc boleh kosong bila
     * sumber tidak menampilkannya, tetapi bila diisi tidak boleh bertentangan dengan statusnya.
     */
    public function alternativeEvidence(Transaction $order, array $input): ?array
    {
        $attempt = $this->evidenceTarget($order);
        $statement = $input['statement'] ?? null;
        if (! $attempt || ! is_array($statement) || ! SupplierEvidence::intact($order->id)) {
            return null;
        }
        $statement = array_filter(array_intersect_key($statement, array_flip(['ref_id', 'customer_no', 'buyer_sku_code', 'status', 'rc'])),
            fn ($value) => $value !== null && $value !== '');
        $result = $this->statementResult($order, $attempt, $statement);

        return $result === null ? null : ['attempt_id' => $attempt->id, 'statement' => $statement, 'result' => $result];
    }

    private function statementResult(Transaction $order, TransactionAttempt $attempt, array $statement): ?string
    {
        $result = ['Sukses' => 'success', 'Gagal' => 'failed'][$statement['status'] ?? ''] ?? null;

        return $result !== null && AttemptEvidence::matches($order, $attempt, $statement)
            && (! isset($statement['rc']) || AttemptEvidence::result($order, $attempt, $statement) === $result) ? $result : null;
    }

    /**
     * Dijalankan saat admin kedua menyetujui, di bawah kunci sesi pesanan dan kunci baris pesanan,
     * sama seperti callback. Tinjauan tidak pernah dibersihkan di sini. SN tetap kosong sampai bukti
     * pemasok yang sah tiba.
     */
    public function applyAlternativeEvidence(Transaction $order, int $checkerId, int $approvalId): bool
    {
        $grant = ApprovalGrant::consume($approvalId, 'transaction.evidence', $order->id, $checkerId);
        $payload = $grant->data;
        $order = Transaction::lockForUpdate()->findOrFail($order->id);
        $check = json_decode($grant->decision_check, true);
        $attempt = $this->evidenceTarget($order);
        if (! $attempt || $attempt->id !== $payload['attempt_id'] || ! SupplierEvidence::intact($order->id)
            || $this->statementResult($order, $attempt, $payload['statement']) !== $payload['result']) {
            return false;
        }
        SupplierEvidence::record($order, $attempt, 'dual_control', [
            'ref_id' => $attempt->supplier_ref_id, 'statement' => $payload['statement'], 'artifact' => $payload['artifact'], 'check' => $check,
        ], $payload['result'], null, $checkerId, SupplierEvidence::TRANSCRIPTION, $approvalId);
        $attempt->update(['result' => $payload['result'], 'trust' => SupplierEvidence::TRANSCRIPTION, 'approval_id' => $approvalId]);
        $order->update(['needs_review' => true]);

        return $this->finish($order, $payload['result'] === 'success' ? 'success' : 'failed');
    }

    /**
     * SN asli pemasok yang ditahan pada pesanan sukses, untuk dilepas dua admin. Hanya dari bukti
     * bertanda tangan yang rantainya utuh. Alasan missing dan invalid tidak pernah bisa dilepas.
     *
     * @return array{attempt_id: int, reason: string, sn_hash: string}|null
     */
    public function heldSerial(Transaction $order): ?array
    {
        $held = $this->heldValue($order);

        return $held ? ['attempt_id' => $held[0], 'reason' => $held[2], 'sn_hash' => $order->serialMac($held[1])] : null;
    }

    /** @return array{0: int, 1: string, 2: string}|null ID upaya, SN asli, alasan ditahan */
    public function heldValue(Transaction $order): ?array
    {
        if ($order->status !== 'success' || $order->sn !== null || AttemptEvidence::hasConflict($order)) {
            return null;
        }
        $attempt = $order->attempts()->where('result', 'success')->latest('id')->first();
        $rows = $attempt ? SupplierEvidence::rows($order->id) : null;
        foreach (array_reverse($rows ?? []) as $row) {
            if ((int) $row->transaction_attempt_id === $attempt->id && $row->trust === SupplierEvidence::VERIFIED
                && $row->classification === 'success' && AttemptEvidence::result($order, $attempt, $row->data) === 'success') {
                $price = self::providerPrice($row->data['price'] ?? null);
                if ($price !== null && $price > $order->max_cost && ! $this->reconciledSerial($order, $attempt, $price)) {
                    return null;
                }
                $sn = $row->data['sn'] ?? null;
                $reason = $order->inspectSerial($sn)[1];

                return ($reason === null || in_array($reason, SerialNumber::RELEASABLE, true)) ? [$attempt->id, $sn, $reason ?? 'transcription'] : null;
            }
        }

        return null;
    }

    // Rekonsiliasi biaya tidak memberikan pengecualian atas kebijakan SN.
    private function reconciledSerial(Transaction $order, TransactionAttempt $attempt, int $price): bool
    {
        $grant = DB::table('approval_requests')->where('target_type', 'transaction')->where('target_id', $order->id)
            ->where('action_type', ApprovalService::EXCESS)->whereNotNull('executed_at')->first();
        if (! $grant || ! ApprovalGrant::executed($grant->id, ApprovalService::EXCESS, $order->id)) {
            return false;
        }
        $payload = ApprovalGrant::payload($grant);

        return $order->cost === $price && $payload['actual_cost'] === $price && $payload['attempt_id'] === $attempt->id
            && AttemptEvidence::verified($order, $attempt, 'success');
    }

    // Dijalankan saat admin kedua menyetujui. SN diambil dari bukti pemasok, bukan diketik admin.
    public function releaseSerial(Transaction $order, int $approvalId, int $checkerId): bool
    {
        $grant = ApprovalGrant::consume($approvalId, 'transaction.release_sn', $order->id, $checkerId);
        $payload = $grant->data;
        $order = Transaction::lockForUpdate()->findOrFail($order->id);
        $held = $this->heldValue($order);
        if ($held === null || $held[0] !== $payload['attempt_id'] || ! IntegrityKey::verify('sn.proposal', $order->id.'|'.$held[1], $payload['sn_hash'])) {
            return false;
        }
        $order->update(['sn' => $held[1], 'sn_approval_id' => $grant->id,
            'sn_release_hash' => IntegrityKey::mac('sn.release.v2', ApprovalGrant::releaseFields($grant, $held[1]))]);
        $this->webhooks->scheduleUpdate($order, $grant->request_id);

        return true;
    }

    /**
     * Tinjauan boleh ditutup satu admin hanya bila bukti lengkap: tanpa konflik, sukses dengan SN
     * yang tampil ke member dan harga pemasok terverifikasi di bawah batas, atau gagal yang dananya
     * sudah kembali. Selain itu penutupan memerlukan persetujuan dua admin (transaction.resolve).
     */
    public function reviewComplete(Transaction $order): bool
    {
        if ($order->status === 'pending' || $order->send_token !== null || AttemptEvidence::hasConflict($order)) {
            return false;
        }
        if ($order->status === 'failed') {
            return $order->mode !== 'production' || AttemptEvidence::refunded($order);
        }
        $attempt = $order->attempts()->where('result', 'success')->latest('id')->first();
        $price = self::providerPrice($attempt?->raw_response['price'] ?? null);
        // Pemasok ini memang tidak mengirim SN. SN yang ada tetapi ditahan tetap perlu dua admin.
        $serial = $order->memberSn() !== null
            || ($attempt && AttemptEvidence::tracked($attempt) && ! isset($attempt->raw_response['sn']));

        return $serial && $price !== null && $price === $order->cost && $price <= $order->max_cost;
    }

    // Cek prabayar adalah topup ulang. Wajib ada bukti pemasok menerima referensi ini.
    public function confirmedPending(Transaction $order): ?TransactionAttempt
    {
        $attempts = $order->attempts()->oldest('id')->get();
        $attempt = $attempts->pop();
        if (DB::table('audit_logs')->where('subject_type', 'transaction')->where('subject_id', $order->id)
            ->where('action', 'transaction.lease_released')->exists()
            || $order->mode !== 'production' || $order->status !== 'pending' || $order->created_at->lte(now()->subDays(89))
            || AttemptEvidence::hasConflict($order) || $attempt?->result !== 'pending'
            || ! AttemptEvidence::allFailed($order, $attempts)
            || $attempt->updated_at->gt(now()->subMinute())) {
            return null;
        }

        return $this->sameBuyer($order) && $order->send_token === null
            && AttemptEvidence::verified($order, $attempt, 'acknowledged')
            && $attempt->request['max_price'] === $order->cost ? $attempt : null;
    }

    // Hanya sesudah operator memastikan proses pemegang token sudah berhenti permanen.
    // Tunggu tenggat agar penyelesaian 02 tidak pernah memicu failover baru.
    // Urutan kunci sama dengan callback: kunci sesi pesanan, lalu baris pesanan, sehingga bukti
    // terminal yang sedang ditulis callback selalu terlihat sebelum keputusan diambil.
    // Operator wajib admin aktif. Identitas, alasan dan pengguna OS dicatat di audit yang sama.
    public function settleStoppedSend(string $trxId, string $token, int $actorId, string $reason, string $otp, bool $releaseLease = false): bool
    {
        $id = Transaction::query()->useWritePdo()->where('trx_id', $trxId)->value('id');
        if ($id === null || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
            AdminAudit::cli('h2h:settle-stopped', 'transaction.recovery_denied', 'transaction', $id ?? 0, null, 'denied',
                $id === null ? 'unknown_target' : 'invalid_reason', ['claimed_actor' => $actorId]);

            return false;
        }
        $settled = false;
        $gate = app(TwoFactorGate::class);
        $recover = function () use ($id, $token, $actorId, $reason, $gate, $otp, $releaseLease, &$settled) {
            $settled = false;
            $actor = ActiveAccount::lock($actorId, exclusive: true);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $gate->consume($actorId, $otp);
            $settled = $this->settleStoppedLocked($id, $token, $actor->id, $reason, $releaseLease);
            if (! $settled) {
                throw new H2hException('24', 'Bukti atau izin pemulihan tidak cocok.', 409);
            }
        };
        try {
            $gate->guard($actorId, 'cli', fn () => (new DigiflazzSendLock)->callback($id, $recover));
        } catch (H2hException $error) {
            AdminAudit::cli('h2h:settle-stopped', 'transaction.recovery_denied', 'transaction', $id, null, 'denied',
                $error instanceof TwoFactorFailed ? 'invalid_otp' : $error->reason, ['claimed_actor' => $actorId]);

            return false;
        }

        return $settled;
    }

    private function settleStoppedLocked(int $id, string $token, int $actorId, string $reason, bool $releaseLease): bool
    {
        $order = Transaction::lockForUpdate()->find($id);
        if (! $order || $order->status !== 'pending' || $order->send_token !== $token
            || ! $order->created_at->lt(now()->subMinutes(15)) || ! $this->sameBuyer($order)
            || AttemptEvidence::hasConflict($order) || ! AttemptEvidence::debitMatches($order)) {
            return false;
        }
        $attempts = $order->attempts()->oldest('id')->get();
        $attempt = $attempts->pop();
        if (! $attempt || ! AttemptEvidence::allFailed($order, $attempts)
            || ($attempt->result === 'pending' ? ! $releaseLease || $attempt->send_state !== AttemptEvidence::STARTED
                : $releaseLease || ! AttemptEvidence::verified($order, $attempt, $attempt->result))) {
            return false;
        }

        $order->update(['send_token' => null, 'needs_review' => true]);
        if ($attempt->result !== 'pending') {
            $this->settleLocked($order, $attempt, operator: true);
        }
        AdminAudit::cli('h2h:settle-stopped', $attempt->result === 'pending' ? 'transaction.lease_released' : 'transaction.sender_recovered',
            'transaction', $order->id, $actorId, 'success', $reason, [
                'attempt' => $attempt->id, 'result' => $attempt->result, 'sender_state' => 'operator_attestation_only',
            ]);

        return true;
    }

    /**
     * Pemanggil harus memegang kunci baris pesanan. Hanya bertindak sesudah jendela 15 menit.
     *
     * Upaya terakhir yang masih reserved tanpa respons terbukti belum pernah dikirim hanya bila
     * klaim atomik reserved -> unsent menang di baris upaya. send_token yang kosong bukan bukti:
     * yang menentukan adalah klaim pada baris yang sama dengan klaim kirim reserved -> started.
     * Upaya started, data lama tanpa status, atau respons tersimpan tetap ditinjau, tanpa refund.
     */
    public function recoverLocked(Transaction $order): bool
    {
        if ($order->status !== 'pending' || ! $order->created_at->lt(now()->subMinutes(15))) {
            return false;
        }

        $attempt = $order->attempts()->latest('id')->first();
        if ($attempt && $attempt->result === 'pending' && $attempt->raw_response === null
            && AttemptEvidence::pristineReservation($order, $attempt)
            && TransactionAttempt::query()->toBase()->where('id', $attempt->id)->where('result', 'pending')
                ->where('send_state', AttemptEvidence::RESERVED)->update(['send_state' => AttemptEvidence::UNSENT, 'result' => 'unsent']) === 1) {
            SupplierEvidence::record($order, $attempt, 'reservation', ['ref_id' => $attempt->supplier_ref_id,
                'from' => 'reserved', 'to' => 'unsent'], 'unsent', trust: 'local_transition');
            $order->update(['send_token' => null]);
            DB::table('audit_logs')->insert([
                'action' => 'transaction.unsent_recovered', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                'after' => json_encode(['attempt' => $attempt->id], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $this->recoverExpiredLocked($order, $attempt->id);
        }
        if ($order->send_token !== null) {
            $order->update(['needs_review' => true]);

            return true;
        }

        return $this->recoverExpiredLocked($order);
    }

    private function recoverExpiredLocked(Transaction $order, ?int $unsentId = null): bool
    {
        $attempts = $order->attempts()->get();
        $safe = $attempts->isEmpty()
            ? $order->supplier_product_id === null
            : AttemptEvidence::allFailed($order, $attempts->reject(fn ($attempt) => $attempt->id === $unsentId));
        if (! $safe || ! AttemptEvidence::debitMatches($order) || AttemptEvidence::hasConflict($order)) {
            $order->update(['needs_review' => true]);

            return true;
        }

        if ($this->finish($order, 'failed')) {
            DB::table('audit_logs')->insert([
                'action' => 'transaction.expired', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                'after' => json_encode(['attempts' => $attempts->count()]), 'created_at' => now(),
            ]);
        }

        return true;
    }

    public function poll(): void
    {
        $this->pollSerials();
        $this->pollReturns();
        // Pesanan sandbox memakai skenario tetap (misalnya DEV-PENDING) dan tidak dipulihkan poller.
        Transaction::where('status', 'pending')->where('mode', 'production')->where('created_at', '<', now()->subMinutes(15))
            ->eachById(function ($candidate) {
                $track = DB::transaction(function () use ($candidate) {
                    $order = Transaction::lockForUpdate()->findOrFail($candidate->id);
                    $this->recoverLocked($order);
                    $attempt = $order->attempts()->latest('id')->first();

                    return $attempt && $attempt->result === 'pending' && AttemptEvidence::tracked($attempt);
                }, 3);
                // Makin lama menunggu makin jarang dibaca, agar batas permintaan pemasok tidak habis.
                $age = $candidate->created_at->diffInHours(now());
                if ($track && Cache::add('supplier-status:'.$candidate->id, true, now()->addSeconds($age < 1 ? 50 : ($age < 24 ? 540 : 3540)))) {
                    ProcessTransaction::dispatch($candidate->id)->onQueue('poller');
                }
            });
        Transaction::where('status', 'pending')->where('mode', 'production')->where('created_at', '>=', now()->subMinutes(15))
            ->where('created_at', '<=', now()->subMinute())->eachById(function ($order) {
                ProcessTransaction::dispatch($order->id)->onQueue('poller');
            });
    }

    private function pollReturns(): void
    {
        Transaction::where('status', 'success')->whereNotNull('quantity')->where('refunded_cost', 0)->where('mode', 'production')
            ->where('environment', TradingMode::guard())->where('finalized_at', '>', now()->subDays(7))->where('finalized_at', '<', now()->subHours(6))
            ->eachById(function (Transaction $order) {
                if (Cache::add('supplier-return:'.$order->id, true, now()->addDay())) {
                    ProcessTransaction::dispatch($order->id)->onQueue('poller');
                }
            });
    }

    /** Kode yang menyusul dibaca berkala selama tiga hari, makin lama makin jarang. */
    private function pollSerials(): void
    {
        if (SupplierRegistry::primary() !== SupplierRegistry::OMNISAKU) {
            return;
        }
        Transaction::where('status', 'success')->whereNull('sn')->where('mode', 'production')->where('environment', TradingMode::guard())
            ->where('finalized_at', '>', now()->subDays(3))
            ->whereIn('product_id', DB::table('products')->select('products.id')->join('categories', 'categories.id', '=', 'products.category_id')
                ->whereIn('categories.slug', self::CODE_CATEGORIES))
            ->eachById(function (Transaction $order) {
                $age = $order->finalized_at->diffInHours(now());
                if ($age >= 1 && ! $order->needs_review) {
                    $order->update(['needs_review' => true]);
                }
                if (Cache::add('supplier-serial:'.$order->id, true, now()->addSeconds($age < 1 ? 50 : ($age < 24 ? 540 : 3540)))) {
                    ProcessTransaction::dispatch($order->id)->onQueue('poller');
                }
            });
    }
}
