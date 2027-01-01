<?php

namespace App\Services\Suppliers;

use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\ApprovalGrant;
use App\Services\IntegrityKey;
use App\Services\TradingMode;
use Illuminate\Support\Facades\DB;

/**
 * Aturan bersama untuk membaca hasil upaya pemasok dan memutuskan apakah dana boleh kembali.
 * Dipakai TransactionProcessor dan WalletService, sehingga tidak ada dua definisi "gagal".
 * Pemanggil memegang kunci baris pesanan.
 */
final class AttemptEvidence
{
    // 01/70 (timeout), 49 (duplikat) dan 50 (tidak ditemukan) bukan bukti aman untuk mengirim ulang ke seller lain.
    private const FAILED = ['02', '51', '52', '53', '54', '55', '57', '58', '59', '71', '72', '73', '74', '84'];

    // Digiflazz: transaksi tidak terbentuk. Penolakan cek tidak menjelaskan hasil POST sebelumnya.
    public const REJECTED = ['43', '62', '66', '68', '69'];

    // transaction_attempts.send_state
    public const RESERVED = 'reserved';

    public const STARTED = 'started';

    public const UNSENT = 'unsent';

    /** Upaya ke pemasok tanpa callback. Pesanan ulang dilarang, hanya status yang dibaca. */
    public static function tracked(TransactionAttempt $attempt): bool
    {
        return in_array($attempt->request['supplier'] ?? null, SupplierRegistry::TRACKED, true);
    }

    /** Produk digital dikirim manual dan datanya dibaca pemilik lewat jalur privat, bukan lewat SN. */
    public static function digital(?TransactionAttempt $attempt): bool
    {
        return ($attempt?->request['supplier'] ?? null) === SupplierRegistry::OMNISAKU && ($attempt->request['terms']['type'] ?? null) === 'digital';
    }

    public static function validRequest(Transaction $order, TransactionAttempt $attempt): bool
    {
        $request = $attempt->request;

        return ($request['ref_id'] ?? null) === $attempt->supplier_ref_id
            && ($request['customer_no'] ?? null) === $order->destination.$order->zone
            && is_string($request['buyer_sku_code'] ?? null) && $request['buyer_sku_code'] !== ''
            && is_int($request['max_price'] ?? null) && $request['max_price'] > 0 && $request['max_price'] <= $order->max_cost
            && ($request['quantity'] ?? null) === $order->quantity && ($order->quantity !== null) === self::gradual($attempt)
            && ($order->quantity === null || (($request['destination'] ?? null) === $order->destination && ($request['zone'] ?? null) === null
                && ($request['terms']['input_version'] ?? null) === ($order->service_snapshot['version'] ?? null)
                && $request['buyer_sku_code'] === ($order->service_snapshot['code'] ?? null)))
            && ($order->extra_data === null ? ! isset($request['extra_hash'])
                : IntegrityKey::verify('order.extra', $order->id.'|'.$order->extra_data, $request['extra_hash'] ?? null));
    }

    /** Isian pembeli hanya tersimpan terenkripsi di pesanannya. Upaya memuat sidiknya, supaya kiriman ulang pasti sama. */
    public static function extraHash(Transaction $order): ?string
    {
        return $order->extra_data === null ? null : IntegrityKey::mac('order.extra', $order->id.'|'.$order->extra_data);
    }

    /** Layanan per jumlah dikerjakan bertahap, jadi hasilnya dapat menunggu berjam-jam dan dapat terkirim sebagian. */
    public static function gradual(?TransactionAttempt $attempt): bool
    {
        return ($attempt?->request['supplier'] ?? null) === SupplierRegistry::OMNISAKU && ($attempt->request['terms']['type'] ?? null) === 'sosmed';
    }

    public static function matches(Transaction $order, TransactionAttempt $attempt, array $raw): bool
    {
        return self::validRequest($order, $attempt)
            && ($raw['ref_id'] ?? null) === $attempt->supplier_ref_id
            && ($raw['customer_no'] ?? null) === $attempt->request['customer_no']
            && ($raw['buyer_sku_code'] ?? null) === $attempt->request['buyer_sku_code']
            && ($order->quantity === null || (($raw['quantity'] ?? null) === $order->quantity
                && ($raw['extra_hash'] ?? null) === ($attempt->request['extra_hash'] ?? null)));
    }

    public static function result(Transaction $order, TransactionAttempt $attempt, array $raw, bool $initialRejection = false): string
    {
        return match (true) {
            ! self::matches($order, $attempt, $raw) => 'pending',
            ($raw['status'] ?? null) === 'Sukses' && ($raw['rc'] ?? null) === '00' => 'success',
            ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::FAILED, true) => 'failed',
            $initialRejection && ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::REJECTED, true) => 'failed',
            default => 'pending',
        };
    }

    public static function acknowledged(Transaction $order, TransactionAttempt $attempt, array $raw): bool
    {
        return ($raw['status'] ?? null) === 'Pending' && ($raw['rc'] ?? null) === '03'
            && self::matches($order, $attempt, $raw);
    }

    public static function storedResult(Transaction $order, TransactionAttempt $attempt): string
    {
        return self::result($order, $attempt, $attempt->raw_response ?? [], (bool) $attempt->initial_rejection);
    }

    public static function pristineReservation(Transaction $order, TransactionAttempt $attempt): bool
    {
        if ($attempt->transaction_id != $order->id || $attempt->send_state !== self::RESERVED
            || $attempt->result !== 'pending' || $attempt->raw_response !== null || $attempt->trust !== null) {
            return false;
        }
        $rows = SupplierEvidence::rows($order->id);
        if ($rows === null) {
            return false;
        }
        foreach ($rows as $row) {
            if ((int) $row->transaction_attempt_id === $attempt->id) {
                return false;
            }
        }

        return self::allFailed($order, $order->attempts()->where('id', '!=', $attempt->id)->get());
    }

    public static function allFailed(Transaction $order, iterable $attempts): bool
    {
        $rows = SupplierEvidence::rows($order->id);
        if ($rows === null) {
            return false;
        }
        foreach ($attempts as $attempt) {
            if (! self::provenFailed($order, $attempt, $rows)) {
                return false;
            }
        }

        return true;
    }

    public static function verified(Transaction $order, TransactionAttempt $attempt, string $expected, ?array $rows = null): bool
    {
        if ($attempt->transaction_id != $order->id || $attempt->trust !== SupplierEvidence::VERIFIED) {
            return false;
        }
        $found = false;
        foreach ($rows ?? SupplierEvidence::rows($order->id) ?? [] as $row) {
            if ((int) $row->transaction_attempt_id !== $attempt->id) {
                continue;
            }
            if ($row->classification === 'conflict' || (in_array($row->classification, ['success', 'failed', 'unsent'], true)
                && $row->classification !== $expected)) {
                return false;
            }
            if ($row->trust !== SupplierEvidence::VERIFIED || $row->classification !== $expected
                || ! self::matches($order, $attempt, $row->data)) {
                continue;
            }
            $result = $expected === 'acknowledged' ? self::acknowledged($order, $attempt, $row->data)
                : self::result($order, $attempt, $row->data, $attempt->initial_rejection && in_array($row->source, ['send', 'stale_first'], true)) === $expected;
            if ($result && IntegrityKey::encode($attempt->raw_response ?? []) === IntegrityKey::encode($row->data)) {
                $found = true;
            }
        }

        return $found;
    }

    /** Bukti terakhir harus menyatakan pengembalian tepat pada pesanan ini, bukan hanya sukses atau notifikasi. */
    public static function partialReturned(Transaction $order, int $cost): bool
    {
        $attempt = $order->attempts()->latest('id')->lockForUpdate()->first();
        if (! self::gradual($attempt) || $attempt->result !== 'success' || $attempt->send_state !== self::STARTED || $attempt->approval_id !== null
            || $attempt->supplier_product_id !== $order->supplier_product_id || $order->send_token !== null || $order->cost > $order->max_cost
            || ($rows = SupplierEvidence::rows($order->id)) === null || ! self::verified($order, $attempt, 'success', $rows)) {
            return false;
        }
        $last = end($rows);
        $data = $last->data;

        return (int) $last->transaction_attempt_id === $attempt->id && $last->classification === 'success'
            && $last->trust === SupplierEvidence::VERIFIED && in_array($last->source, ['send', 'check'], true)
            && self::result($order, $attempt, $data) === 'success' && ($data['provider_status'] ?? null) === 'partial'
            && isset($data['provider_ref']) && $data['provider_ref'] === ($attempt->raw_response['provider_ref'] ?? null)
            && ($data['price'] ?? null) === $order->cost && ($data['refunded_amount'] ?? null) === $cost;
    }

    public static function hasConflict(Transaction $order): bool
    {
        // Kolom dibaca dari baris yang sudah dikunci. Audit lama tetap dihitung bila kolomnya diubah.
        return $order->conflict_at !== null
            || DB::table('audit_logs')->useWritePdo()->where('subject_type', 'transaction')->where('subject_id', $order->id)
                ->where('action', 'transaction.conflict')->exists();
    }

    public static function debitMatches(Transaction $order): bool
    {
        if ($order->mode === 'sandbox') {
            return true;
        }
        $entries = DB::table('balance_mutations')->useWritePdo()->where('reference_type', 'transaction')->where('reference_id', $order->id);

        return $order->environment === TradingMode::guard() && $order->price > 0
            && ! (clone $entries)->whereIn('type', ['refund', 'partial_refund'])->exists()
            && $entries->where('user_id', $order->user_id)->where('type', 'purchase')->where('amount', -$order->price)->exists();
    }

    public static function refunded(Transaction $order): bool
    {
        return DB::table('balance_mutations')->useWritePdo()->where('reference_type', 'transaction')
            ->where('reference_id', $order->id)->where('type', 'refund')->exists();
    }

    /**
     * Alasan dana belum boleh kembali, atau null bila seluruh syarat terpenuhi: tidak ada izin kirim
     * aktif, debit asal cocok dan belum dikembalikan, tanpa konflik, rantai bukti utuh, dan setiap
     * upaya terbukti tidak pernah dikirim atau terbukti gagal final oleh bukti bertanda tangan.
     */
    public static function refundBlock(Transaction $order): ?string
    {
        if ($order->mode !== 'production') {
            return 'not_production';
        }
        if ($order->send_token !== null) {
            return 'send_token_active';
        }
        if (! self::debitMatches($order)) {
            return 'debit_mismatch_or_refunded';
        }
        if (self::hasConflict($order)) {
            return 'supplier_conflict';
        }
        $rows = SupplierEvidence::rows($order->id);
        if ($rows === null) {
            return 'evidence_not_intact';
        }
        $attempts = $order->attempts()->oldest('id')->get();
        if ($attempts->isEmpty()) {
            return $order->supplier_product_id === null ? null : 'supplier_chosen_without_attempt';
        }
        foreach ($attempts as $attempt) {
            if (! self::provenUnsent($attempt, $rows) && ! self::provenFailed($order, $attempt, $rows)) {
                return 'attempt_not_terminal';
            }
        }

        return null;
    }

    private static function provenUnsent(TransactionAttempt $attempt, array $rows): bool
    {
        $proofs = array_values(array_filter($rows, fn ($row) => (int) $row->transaction_attempt_id === $attempt->id));
        if (count($proofs) !== 1 || $proofs[0]->source !== 'reservation' || $proofs[0]->classification !== 'unsent'
            || $proofs[0]->provider_ref !== $attempt->supplier_ref_id) {
            return false;
        }

        return $attempt->result === 'unsent' && $attempt->send_state === self::UNSENT && $attempt->raw_response === null;
    }

    private static function provenFailed(Transaction $order, TransactionAttempt $attempt, array $rows): bool
    {
        if ($attempt->result !== 'failed') {
            return false;
        }
        $rows = array_filter($rows, fn ($row) => (int) $row->transaction_attempt_id === $attempt->id);
        if ($attempt->trust === SupplierEvidence::TRANSCRIPTION) {
            if (self::storedResult($order, $attempt) !== 'pending') {
                return false;
            }
            foreach ($rows as $row) {
                if (in_array($row->classification, ['conflict', 'success', 'unsent'], true)) {
                    return false;
                }
            }
            foreach ($rows as $row) {
                if ($row->trust === SupplierEvidence::TRANSCRIPTION && $row->classification === 'failed'
                    && $row->approval_id !== null && (int) $row->approval_id === (int) $attempt->approval_id
                    && ApprovalGrant::executed((int) $row->approval_id, 'transaction.evidence', $order->id)) {
                    return true;
                }
            }

            return false;
        }

        return self::storedResult($order, $attempt) === 'failed' && self::verified($order, $attempt, 'failed', $rows);
    }
}
