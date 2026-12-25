<?php

namespace App\Services\Suppliers;

use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\IntegrityKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Riwayat bukti pemasok append-only.
 *
 * Setiap baris ditandatangani HMAC atas seluruh metadata dan hash baris sebelumnya. Jumlah baris dan
 * hash terakhir disimpan di jangkar terpisah yang diperbarui di transaksi basis data yang sama.
 * Kunci HMAC dan enkripsi berasal dari APP_KEY, tidak ada di basis data. Trigger basis data menolak
 * UPDATE dan DELETE.
 *
 * Tingkat kepercayaan:
 * - verified_provider: respons HTTP pemasok ke permintaan kita, atau callback yang HMAC-nya sah.
 * - operator_transcription: salinan admin dari dashboard atau tiket pemasok. Bukan data pemasok.
 *
 * Batas: DBA dapat mematikan trigger. Perubahan tanpa APP_KEY tetap terdeteksi intact(), kecuali
 * pengembalian bukti dan jangkar bersama-sama ke keadaan lama yang pernah sah.
 *
 * Pemanggil wajib berada dalam transaksi basis data dan memegang kunci baris pesanan.
 */
final class SupplierEvidence
{
    public const VERIFIED = 'verified_provider';

    public const TRANSCRIPTION = 'operator_transcription';

    private const MAC_FIELDS = ['transaction_id', 'transaction_attempt_id', 'sequence', 'source', 'trust', 'provider_ref', 'payload_hash',
        'signature', 'classification', 'actor_id', 'approval_id', 'previous_hash', 'received_at'];

    public static function record(
        Transaction $order,
        ?TransactionAttempt $attempt,
        string $source,
        array|string $payload,
        string $classification,
        ?string $signature = null,
        ?int $actorId = null,
        string $trust = self::VERIFIED,
        ?int $approvalId = null,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Bukti pemasok harus dicatat di dalam transaksi basis data.');
        }
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ref = self::data($body)['ref_id'] ?? null;
        $anchor = DB::table('supplier_evidence_anchors')->useWritePdo()->where('transaction_id', $order->id)->first();
        $last = (int) DB::table('supplier_evidence')->useWritePdo()->where('transaction_id', $order->id)->max('sequence');
        $row = [
            'transaction_id' => $order->id, 'transaction_attempt_id' => $attempt?->id,
            // Bukti baru tetap dicatat pada rantai yang rusak, tetapi tidak pernah memperbaikinya.
            'sequence' => max($last, (int) $anchor?->evidence_count) + 1,
            'source' => $source, 'trust' => $trust,
            'provider_ref' => is_string($ref) ? mb_substr($ref, 0, 100) : null,
            'payload_hash' => IntegrityKey::mac('evidence.payload', $body), 'signature' => $signature,
            'classification' => $classification, 'actor_id' => $actorId, 'approval_id' => $approvalId,
            'previous_hash' => $anchor?->last_evidence_hash, 'received_at' => now()->utc()->format('Y-m-d H:i:s'),
        ];
        $row['chain_hash'] = IntegrityKey::mac('evidence.chain', self::fields((object) $row));
        DB::table('supplier_evidence')->insert($row + ['payload' => Crypt::encryptString($body)]);

        DB::table('transactions')->where('id', $order->id)->increment('evidence_count');
        $next = ['evidence_count' => (int) $anchor?->evidence_count + 1, 'last_evidence_hash' => $row['chain_hash']];
        $next['mac'] = self::anchorMac($order->id, $next['evidence_count'], $next['last_evidence_hash']);
        if ($anchor === null) {
            DB::table('supplier_evidence_anchors')->insert(['transaction_id' => $order->id] + $next);
        } elseif (DB::table('supplier_evidence_anchors')->where('transaction_id', $order->id)
            ->where('last_evidence_hash', $anchor->last_evidence_hash)->update($next) !== 1) {
            throw new RuntimeException('Jangkar bukti berubah saat bukti dicatat.');
        }
    }

    /** False bila ada bukti yang diubah, dihapus, dipindah, disusun ulang, bercabang atau hilang. */
    public static function intact(int $transactionId): bool
    {
        return self::rows($transactionId) !== null;
    }

    /**
     * Satu-satunya jalan membaca isi bukti. Null bila rantai tidak utuh, sehingga pemanggil tidak
     * bisa memakai isi bukti yang tidak terverifikasi. Isi tidak boleh ditulis ke log atau audit.
     *
     * @return list<object>|null baris berurutan, dengan properti data (isi terdekripsi)
     */
    public static function rows(int $transactionId): ?array
    {
        $anchor = DB::table('supplier_evidence_anchors')->useWritePdo()->where('transaction_id', $transactionId)->first();
        $rows = DB::table('supplier_evidence')->useWritePdo()->where('transaction_id', $transactionId)->orderBy('sequence')->get()->all();
        if (count($rows) !== (int) $anchor?->evidence_count || ($anchor && ! IntegrityKey::verify('evidence.anchor',
            self::anchorFields($transactionId, (int) $anchor->evidence_count, $anchor->last_evidence_hash), $anchor->mac))) {
            return null;
        }
        $previous = null;
        foreach ($rows as $index => $row) {
            try {
                $body = Crypt::decryptString($row->payload);
            } catch (DecryptException) {
                return null;
            }
            if ((int) $row->sequence !== $index + 1 || $row->previous_hash !== $previous
                || ! IntegrityKey::verify('evidence.payload', $body, $row->payload_hash)
                || ! IntegrityKey::verify('evidence.chain', self::fields($row), $row->chain_hash)) {
                return null;
            }
            $previous = $row->chain_hash;
            $row->data = self::data($body);
        }
        if ($previous !== $anchor?->last_evidence_hash || ! self::complete($transactionId, $rows)) {
            return null;
        }

        return $rows;
    }

    /** Upaya yang hasilnya final sesudah riwayat bukti ada wajib punya bukti. Tabel kosong bukan tanda utuh. */
    private static function complete(int $transactionId, array $rows): bool
    {
        if ((int) DB::table('transactions')->useWritePdo()->where('id', $transactionId)->value('evidence_count') !== count($rows)) {
            return false;
        }
        $covered = array_filter(array_map(fn ($row) => (int) $row->transaction_attempt_id, $rows));

        $missing = DB::table('transaction_attempts')->useWritePdo()->where('transaction_id', $transactionId)
            ->when($covered, fn ($query) => $query->whereNotIn('id', $covered))
            ->get(['result', 'trust', 'raw_response', 'send_state']);
        foreach ($missing as $attempt) {
            if ($attempt->result !== 'pending' || $attempt->trust !== null) {
                return false;
            }
            if ($attempt->raw_response !== null) {
                // Hanya sentinel lokal driver yang tidak mempunyai badan respons provider.
                $raw = json_decode($attempt->raw_response, true);
                if ($attempt->send_state !== 'started'
                    || ! in_array($raw, [['error' => 'network'], ['error' => 'invalid_response']], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** ID upaya terakhir sebelum riwayat bukti ada. Nilai yang tidak bertanda sah dibaca sebagai nol. */
    public static function baseline(): int
    {
        [$id, $mac] = explode(':', (string) DB::table('settings')->where('key', 'evidence_baseline')->value('value'), 2) + [1 => null];

        return ctype_digit($id) && IntegrityKey::verify('evidence.baseline', $id, $mac) ? (int) $id : 0;
    }

    private static function data(string $body): array
    {
        $decoded = json_decode($body, true);
        $data = is_array($decoded) ? ($decoded['data'] ?? $decoded) : [];

        return is_array($data) ? $data : [];
    }

    // Tipe disamakan: driver basis data dapat mengembalikan angka sebagai string.
    private static function fields(object $row): array
    {
        $fields = [];
        foreach (self::MAC_FIELDS as $name) {
            $fields[$name] = $row->{$name} === null ? null : (string) $row->{$name};
        }

        return $fields;
    }

    private static function anchorFields(int $transactionId, int $count, string $hash): array
    {
        return ['transaction_id' => $transactionId, 'evidence_count' => $count, 'last_evidence_hash' => $hash];
    }

    private static function anchorMac(int $transactionId, int $count, string $hash): string
    {
        return IntegrityKey::mac('evidence.anchor', self::anchorFields($transactionId, $count, $hash));
    }
}
