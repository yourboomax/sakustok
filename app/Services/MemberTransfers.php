<?php

namespace App\Services;

use App\Models\BalanceMutation;
use App\Models\MemberTransfer;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

/**
 * Bagian WalletService. Semua debit dan kredit memakai change() agar saldo cache,
 * riwayat dan transaksi sumber selalu dikomit bersama. Tidak ada jalur kredit bebas.
 */
trait MemberTransfers
{
    public static function transfersEnabled(): bool
    {
        return config('h2h.member_transfers') === true && (TradingMode::current() === 'live'
            || (TradingMode::current() === 'mock' && app()->runningUnitTests()));
    }

    public function reviewTransfer(User $sender, int $recipientId, string $kind, int $amount, string $requestId): array
    {
        if (! self::transfersEnabled()) {
            throw new H2hException('22', 'Pengiriman saldo belum dibuka.', 503);
        }
        if (! in_array($kind, ['transfer', 'voucher'], true) || $amount < 1 || $amount > 999999999999 || ! Str::isUuid($requestId)) {
            throw new H2hException('23', 'Periksa nominal dan jenis pengiriman.');
        }

        return DB::transaction(function () use ($sender, $recipientId, $kind, $amount, $requestId) {
            [$source, $recipient, $link] = app(MemberNetwork::class)->lockRecipient($sender, $recipientId);
            if (! $source->security_pin_hash) {
                throw new H2hException('23', 'Buat PIN keamanan terlebih dahulu.');
            }
            $label = MemberNetwork::label($recipient);
            $review = Crypt::encryptString(json_encode([
                'purpose' => 'member_transfer', 'source' => $source->id, 'target' => $recipient->id, 'link' => $link, 'label' => $label,
                'kind' => $kind, 'amount' => $amount, 'request' => strtolower($requestId),
                'until' => now()->addMinutes(10)->timestamp, 'mode' => TradingMode::guard(),
            ], JSON_THROW_ON_ERROR));

            return compact('kind', 'amount', 'label', 'review');
        }, 3);
    }

    /** @return array{transfer: MemberTransfer, code: ?string, duplicate: bool} */
    public function confirmTransfer(User $sender, string $review, string $pin, ?string $otp = null): array
    {
        try {
            $data = json_decode(Crypt::decryptString($review), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $data = null;
        }

        if (($data['purpose'] ?? null) !== 'member_transfer' || ($data['source'] ?? null) !== $sender->id || ($data['until'] ?? 0) <= now()->timestamp
            || ($data['mode'] ?? null) !== TradingMode::current()) {
            throw new H2hException('23', 'Konfirmasi sudah tidak berlaku. Periksa kembali pengiriman.');
        }

        $gate = app(TwoFactorGate::class);

        return $gate->transaction($sender->id, 'member_transfer', function () use ($sender, $data, $pin, $otp, $gate) {
            [$source, $recipient, $link] = app(MemberNetwork::class)->lockRecipient($sender, $data['target']);
            if ($link !== $data['link'] || $data['label'] !== MemberNetwork::label($recipient)) {
                throw new H2hException('24', 'Data penerima berubah. Periksa kembali sebelum mengirim.');
            }
            app(SecurityPin::class)->check($source, $pin);
            $transfer = MemberTransfer::where('sender_id', $source->id)->where('request_id', $data['request'])
                ->lockForUpdate()->first();
            if ($transfer) {
                if (! $transfer->isIntact() || $transfer->amount !== $data['amount'] || $transfer->recipient_id !== $recipient->id || $transfer->kind !== $data['kind']) {
                    throw new H2hException('24', 'Referensi pengiriman sudah digunakan untuk data lain.', 409);
                }

                return ['transfer' => $transfer, 'code' => null, 'duplicate' => true];
            }
            if (! self::transfersEnabled() || $data['until'] <= now()->timestamp) {
                throw new H2hException('22', 'Pengiriman belum tersedia atau konfirmasi sudah berakhir.');
            }
            if ($source->hasTwoFactor()) {
                $gate->consume($source->id, $otp);
            }

            $voucher = $data['kind'] === 'voucher';
            $code = $voucher ? strtoupper(bin2hex(random_bytes(16))) : null;
            $transfer = new MemberTransfer([
                'sender_id' => $source->id, 'recipient_id' => $recipient->id,
                'request_id' => $data['request'], 'kind' => $data['kind'], 'amount' => $data['amount'],
                'code_hash' => $code ? hash('sha256', $code) : null,
                'status' => $voucher ? 'held' : 'paid', 'expires_at' => $voucher ? now()->addDay() : null,
                'completed_at' => $voucher ? null : now(),
            ]);
            $transfer->seal();
            $transfer->save();
            $this->change($source->id, -$transfer->amount, $voucher ? 'voucher_hold' : 'transfer_out',
                'member_transfer', $transfer->id, $transfer->reference().' · ke #'.$recipient->id);
            if (! $voucher) {
                $this->change($recipient->id, $transfer->amount, 'transfer_in', 'member_transfer', $transfer->id,
                    $transfer->reference().' · dari #'.$source->id);
            }
            AdminAudit::note($source, 'member_transfer.'.$transfer->status, 'member_transfer', $transfer->id, [
                'amount' => $transfer->amount, 'recipient_id' => $recipient->id, 'kind' => $transfer->kind,
            ]);

            return ['transfer' => $transfer, 'code' => $code ? implode('-', str_split($code, 4)) : null, 'duplicate' => false];
        });
    }

    public function redeemVoucher(User $recipient, string $code): MemberTransfer
    {
        $digest = hash('sha256', strtoupper(str_replace(['-', ' '], '', trim($code))));
        $candidate = MemberTransfer::where('recipient_id', $recipient->id)->where('kind', 'voucher')
            ->where('code_hash', $digest)->first();
        if (! $candidate) {
            throw new H2hException('23', 'Kode voucher tidak berlaku untuk akun ini.');
        }

        return DB::transaction(function () use ($recipient, $candidate, $digest) {
            [$sender, $owner] = app(MemberNetwork::class)->lockPair($candidate->sender_id, $recipient->id);
            $transfer = MemberTransfer::whereKey($candidate->id)->where('sender_id', $sender->id)
                ->where('recipient_id', $owner->id)->where('kind', 'voucher')->where('code_hash', $digest)->lockForUpdate()->firstOrFail();
            if (! $transfer->isIntact()) {
                throw new H2hException('24', 'Voucher tidak dapat diverifikasi.', 409);
            }
            if ($transfer->status === 'paid') {
                return $transfer;
            }
            if ($transfer->status !== 'held' || ! $transfer->expires_at) {
                throw new H2hException('23', 'Voucher sudah tidak berlaku.');
            }
            if ($transfer->expires_at->lte(now())) {
                return $this->finishVoucher($transfer, 'expired', null);
            }

            MemberNetwork::ensureSponsor($sender);

            return $this->finishVoucher($transfer, 'paid', $owner);
        }, 3);
    }

    public function cancelVoucher(User $sender, int $id): MemberTransfer
    {
        return DB::transaction(function () use ($sender, $id) {
            $owner = ActiveAccount::lock($sender->id, exclusive: true);
            MemberNetwork::ensureActive($owner);
            $transfer = MemberTransfer::where('sender_id', $owner->id)->where('kind', 'voucher')->lockForUpdate()->findOrFail($id);
            if ($transfer->status !== 'held') {
                throw new H2hException('24', 'Voucher sudah diproses. Tidak ada perubahan saldo.');
            }

            return $this->finishVoucher($transfer, $transfer->expires_at?->lte(now()) ? 'expired' : 'cancelled', $owner);
        }, 3);
    }

    /** Penyelesaian dana lama tetap berjalan saat penerbitan dimatikan, termasuk untuk akun beku. */
    public function expireVouchers(): int
    {
        $count = $blocked = 0;
        MemberTransfer::where('kind', 'voucher')->where('status', 'held')->where('expires_at', '<=', now())
            ->select('id')->chunkById(100, function ($rows) use (&$count, &$blocked) {
                foreach ($rows as $row) {
                    try {
                        $count += DB::transaction(function () use ($row) {
                            $transfer = MemberTransfer::where('kind', 'voucher')->where('status', 'held')
                                ->where('expires_at', '<=', now())->lockForUpdate()->find($row->id);
                            if (! $transfer) {
                                return 0;
                            }
                            $this->finishVoucher($transfer, 'expired', null);

                            return 1;
                        }, 3);
                    } catch (H2hException $error) {
                        if ($error->reason !== '24') {
                            throw $error;
                        }
                        // Isolasi bukti yang bermasalah. Jangan tahan pengembalian milik member lain.
                        $blocked++;
                    }
                }
            });
        if ($blocked) {
            Log::error('Voucher lewat batas waktu perlu diperiksa di panel Premium.', ['jumlah' => $blocked]);
        }

        return $count;
    }

    private function finishVoucher(MemberTransfer $transfer, string $status, ?User $actor): MemberTransfer
    {
        $debit = BalanceMutation::where('reference_type', 'member_transfer')->where('reference_id', $transfer->id)
            ->where('type', 'voucher_hold')->where('user_id', $transfer->sender_id)->where('amount', -$transfer->amount)
            ->lockForUpdate()->first();
        $paid = $status === 'paid';
        $now = now();
        if (! $transfer->isIntact() || ! $debit || $transfer->amount <= 0 || $transfer->sender_id === $transfer->recipient_id || ! $transfer->expires_at
            || ($paid && $actor?->id !== $transfer->recipient_id)
            || BalanceMutation::where('reference_type', 'member_transfer')->where('reference_id', $transfer->id)
                ->whereIn('type', ['voucher_in', 'voucher_return'])->lockForUpdate()->first()
            || MemberTransfer::whereKey($transfer->id)->where('kind', 'voucher')->where('status', 'held')
                ->when($paid, fn ($query) => $query->where('expires_at', '>', $now))
                ->update(['status' => $status, 'completed_at' => $now]) !== 1) {
            throw new H2hException('24', 'Voucher tidak dapat diselesaikan. Periksa kembali riwayat.', 409);
        }
        $this->change($paid ? $transfer->recipient_id : $transfer->sender_id, $transfer->amount,
            $paid ? 'voucher_in' : 'voucher_return', 'member_transfer', $transfer->id, $transfer->reference());
        AdminAudit::note($actor, 'member_transfer.'.$status, 'member_transfer', $transfer->id, [
            'amount' => $transfer->amount, 'kind' => 'voucher',
        ]);

        return $transfer->refresh();
    }
}
