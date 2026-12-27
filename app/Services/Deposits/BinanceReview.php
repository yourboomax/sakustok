<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\ActiveAccount;
use App\Services\ApprovalGrant;
use App\Services\H2hException;
use App\Services\IntegrityKey;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class BinanceReview
{
    public const ACTION = 'deposit.binance';

    public static function digest(string $reference): string
    {
        $value = strtoupper(trim($reference));
        $normalized = preg_replace('/[^A-Z0-9]/', '', $value);
        if (! preg_match('/\A[A-Z0-9][A-Z0-9_.:-]{5,119}\z/', $value) || strlen($normalized) < 6) {
            throw new H2hException('23', 'Periksa kembali Order ID atau TxID Binance Pay.');
        }

        return hash('sha256', 'binance-pay:v1:'.$normalized);
    }

    /** Mengunci bukti yang pertama dan tidak pernah mengubah saldo. */
    public function submit(User $member, int $id, string $reference): Deposit
    {
        $digest = self::digest($reference);
        try {
            return DB::transaction(function () use ($member, $id, $reference, $digest) {
                $bill = Deposit::where('user_id', $member->id)->where('method', BinancePay::METHOD)
                    ->lockForUpdate()->findOrFail($id);
                $owner = ActiveAccount::lock($member->id);
                if ($bill->environment !== TradingMode::guard() || $owner->role !== 'member' || ! BinancePay::invoice($bill)) {
                    throw new H2hException('23', 'Bukti tagihan tidak cocok. Hubungi admin.', 409);
                }
                if ($bill->manual_submitted_at) {
                    if (self::proof($bill) && hash_equals($bill->manual_proof_hash, $digest)) {
                        return $bill;
                    }
                    throw new H2hException('23', 'Bukti sudah diterima. Hubungi admin jika ada kekeliruan.', 409);
                }
                $now = now();
                if ($bill->status !== 'unpaid' || $bill->needs_review || $bill->expired_at->lte($now)
                    || $bill->manual_proof !== null || $bill->manual_proof_hash !== null || $bill->paid_at !== null) {
                    throw new H2hException('23', 'Tagihan sudah ditutup. Jika sudah membayar, hubungi admin dan jangan membayar ulang.', 409);
                }
                // Tetap terima bukti pembayaran lama saat penerbitan tagihan baru dihentikan.
                $bill->update([
                    'manual_proof' => BinancePay::encrypt([
                        'bill' => $bill->id, 'mac' => $bill->invoice_mac, 'reference' => trim($reference), 'at' => $now->timestamp,
                    ]),
                    'manual_submitted_at' => $now, 'manual_proof_hash' => $digest,
                ]);

                return $bill;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new H2hException('23', 'Bukti tidak dapat digunakan lagi. Periksa riwayat atau hubungi admin.', 409);
        }
    }

    /** Hanya panel admin yang menampilkan referensi lengkap. */
    public static function proof(Deposit $bill): ?string
    {
        $data = BinancePay::decrypt($bill->manual_proof);
        if (! $bill->manual_submitted_at || ! $bill->manual_proof_hash || ! BinancePay::invoice($bill)
            || ($data['bill'] ?? null) !== $bill->id || ($data['mac'] ?? null) !== $bill->invoice_mac
            || ($data['at'] ?? null) !== $bill->manual_submitted_at->timestamp
            || $bill->manual_submitted_at->lt($bill->created_at) || $bill->manual_submitted_at->gte($bill->expired_at)
            || ! is_string($data['reference'] ?? null) || ! hash_equals($bill->manual_proof_hash, self::digest($data['reference']))) {
            return null;
        }

        return $data['reference'];
    }

    public static function propose(?Deposit $bill, array $input): array
    {
        $result = $input['result'] ?? null;
        if (! in_array($result, ['paid', 'failed'], true) || ! $bill) {
            throw new H2hException('23', 'Periksa hasil verifikasi Binance Pay.');
        }
        $receipt = $result === 'paid' ? self::digest((string) ($input['receipt'] ?? '')) : null;

        return self::snapshot($bill, $result, $receipt);
    }

    private static function snapshot(Deposit $bill, string $result, ?string $receipt): array
    {
        if ($bill->status !== 'unpaid' || $bill->paid_at
            || $bill->manual_approval_id || $bill->manual_receipt_hash || $bill->environment !== TradingMode::guard()
            || ! self::proof($bill) || DB::table('balance_mutations')->where('reference_type', 'deposit')
                ->where('reference_id', $bill->id)->exists()) {
            throw new H2hException('22', 'Tagihan tidak dapat diproses atau bukti sudah berubah.', 409);
        }
        if ($receipt && Deposit::where('manual_receipt_hash', $receipt)->exists()) {
            throw new H2hException('24', 'Dana masuk Binance Pay ini sudah dicatat pada tagihan lain.', 409);
        }

        return [
            'result' => $result, 'invoice' => $bill->invoice_mac, 'member' => (int) $bill->user_id,
            'reference' => $bill->merchant_ref, 'amount' => $bill->amount, 'usdt' => BinancePay::invoice($bill)['usdt'],
            'proof' => $bill->manual_proof_hash, 'receipt' => $receipt, 'flagged' => $bill->needs_review,
        ];
    }

    /** Pemanggil memegang kunci tagihan dan kedua akun admin di dalam transaksi keputusan. */
    public static function settle(Deposit $bill, int $approvalId, User $checker, array $check): void
    {
        $grant = ApprovalGrant::consume($approvalId, self::ACTION, $bill->id, $checker->id);
        $data = $grant->data;
        $paid = $data['result'] === 'paid';
        if ($paid && (! is_string($data['receipt']) || ! hash_equals($data['receipt'], $check['receipt'] ?? ''))) {
            throw new H2hException('23', 'ID penerimaan tidak cocok dengan pemeriksaan pertama. Periksa riwayat Binance Pay.', 409);
        }
        $expected = self::snapshot($bill, $data['result'], $data['receipt']);
        if (IntegrityKey::encode($expected) !== IntegrityKey::encode($data)) {
            throw new H2hException('24', 'Bukti pembayaran berubah. Periksa kembali tagihan.', 409);
        }
        if ($paid && ActiveAccount::lock($bill->user_id, exclusive: true)->role !== 'member') {
            throw new H2hException('13', 'Akun penerima tidak aktif.', 403);
        }
        $bill->update([
            'status' => $data['result'], 'needs_review' => false, 'paid_at' => $paid ? now() : null,
            'manual_approval_id' => $approvalId, 'manual_receipt_hash' => $data['receipt'],
        ]);
        if ($paid) {
            app(WalletService::class)->creditDeposit($bill->user_id, $bill->id, $bill->amount);
        }
    }

    public static function intact(Deposit $bill, array $grants): bool
    {
        if (! BinancePay::invoice($bill)) {
            return false;
        }
        if (! $bill->manual_submitted_at) {
            return in_array($bill->status, ['unpaid', 'expired'], true) && ! $bill->manual_proof
                && ! $bill->manual_proof_hash && ! $bill->manual_approval_id && ! $bill->manual_receipt_hash && ! $bill->paid_at;
        }
        if (! self::proof($bill)) {
            return false;
        }
        if ($bill->status === 'unpaid') {
            return ! $bill->manual_receipt_hash && ! $bill->manual_approval_id && ! $bill->paid_at;
        }
        if (! in_array($bill->status, ['paid', 'failed'], true) || ! $bill->manual_approval_id
            || ($bill->status === 'paid') !== (bool) $bill->manual_receipt_hash || ($bill->status === 'paid') !== (bool) $bill->paid_at
            || ($grants[$bill->manual_approval_id]['target'] ?? null) !== $bill->id) {
            return false;
        }
        $payload = $grants[$bill->manual_approval_id]['data'];

        return ($payload['result'] ?? null) === $bill->status && $payload['invoice'] === $bill->invoice_mac
            && $payload['receipt'] === $bill->manual_receipt_hash && $payload['proof'] === $bill->manual_proof_hash;
    }
}
