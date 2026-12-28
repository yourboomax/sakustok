<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\H2hException;
use App\Services\IntegrityKey;
use App\Services\TradingMode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/** Ruang simulasi tertutup. Tidak memiliki jalur ke DepositService, WalletService atau transaksi pemasok. */
final class TripaySandbox
{
    public const AMOUNTS = [50000, 100000, 250000];

    private const TABLE = 'tripay_sandbox_invoices';

    private const INVITATION = 'tripay_sandbox_invitation';

    public function __construct(private TripaySandboxGateway $gateway) {}

    public static function open(): bool
    {
        return config('h2h.tripay_sandbox.enabled') === true && config('h2h.tripay.live') === false
            && TripaySandboxGateway::configured() && ! TradingMode::depositActivated();
    }

    /** Route ini selalu memakai middleware signed dan tidak membuat sesi masuk ke panel member. */
    public function invite(Request $request): void
    {
        $until = (int) $request->query('expires');
        abort_unless(self::open() && $until > now()->timestamp && $request->hasValidSignature(), 403);
        $request->session()->put(self::INVITATION, [
            'expires' => $until, 'visitor' => $request->session()->get(self::INVITATION.'.visitor') ?? Str::random(48),
        ]);
    }

    public function owner(Request $request): ?string
    {
        abort_unless(self::open(), 404);
        if ($user = $request->user()) {
            abort_unless($user->hasVerifiedEmail() && ! $user->isFrozen(), 403);

            return $this->memberOwner($user);
        }
        $invitation = $request->session()->get(self::INVITATION);
        if (($invitation['expires'] ?? 0) <= now()->timestamp || empty($invitation['visitor'])) {
            return null;
        }

        return IntegrityKey::mac('tripay.sandbox.review', $invitation['visitor']);
    }

    private function memberOwner(User $member): string
    {
        return IntegrityKey::mac('tripay.sandbox.member', [$member->id]);
    }

    public function memberEntry(User $member): ?array
    {
        if (! self::open() || ! $member->hasVerifiedEmail() || $member->isFrozen()) {
            return null;
        }

        return ['amounts' => self::AMOUNTS, 'active' => $this->active($this->memberOwner($member))];
    }

    private function merchant(): string
    {
        return hash('sha256', config('h2h.tripay_sandbox.merchant'));
    }

    public function preview(string $owner, int $nominal): array
    {
        abort_unless(self::open() && in_array($nominal, self::AMOUNTS, true), 422);
        $amounts = $this->gateway->fees($nominal);
        $until = now()->addMinutes(5);
        $quote = Crypt::encryptString(json_encode([
            'purpose' => 'tripay-sandbox-v1', 'owner' => $owner, 'merchant' => $this->merchant(),
            'ref' => 'SKS-DEP-'.Str::ulid(), 'expires' => $until->timestamp,
            'method' => TripaySandboxGateway::METHOD, 'nominal' => $nominal,
            'customer' => $amounts->customer, 'gateway' => $amounts->merchant,
        ], JSON_THROW_ON_ERROR));

        return $amounts->memberSummary() + ['quote' => $quote, 'until' => $until->timezone('Asia/Jakarta')->format('H:i:s')];
    }

    public function active(string $owner): ?string
    {
        return DB::table(self::TABLE)->where('owner_hash', $owner)->where('merchant_hash', $this->merchant())
            ->whereIn('status', ['creating', 'unpaid', 'review'])->where('expired_at', '>', now())
            ->orderByDesc('created_at')->value('merchant_ref');
    }

    /** Reservasi unik dikomit sebelum POST. Putus koneksi tidak pernah memicu pengiriman kedua. */
    public function issue(string $owner, string $quote): string
    {
        abort_unless(self::open(), 404);
        try {
            $q = json_decode(Crypt::decryptString($quote), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $q = null;
        }
        if (($q['purpose'] ?? null) !== 'tripay-sandbox-v1' || ($q['owner'] ?? null) !== $owner
            || ($q['merchant'] ?? null) !== $this->merchant() || ($q['method'] ?? null) !== TripaySandboxGateway::METHOD
            || ! in_array($q['nominal'] ?? null, self::AMOUNTS, true)
            || ! is_int($q['expires'] ?? null) || $q['expires'] <= now()->timestamp) {
            throw new H2hException('23', 'Rincian tidak cocok atau sudah kedaluwarsa. Periksa kembali nominal.', 409);
        }

        $ref = $q['ref'];
        $amounts = DepositAmounts::quote(DepositTariff::withoutFees(), TripaySandboxGateway::METHOD, $q['nominal'], $q['customer'], $q['gateway'], 0);
        $start = now()->startOfSecond();
        $expiry = $start->copy()->addHour();
        $reserved = Cache::lock('tripay-sandbox:'.$owner, 15)->get(function () use ($owner, $ref, $amounts, $start, $expiry) {
            if (DB::table(self::TABLE)->where('merchant_ref', $ref)->where('owner_hash', $owner)->exists()) {
                return false;
            }
            if ($this->active($owner) !== null) {
                throw new H2hException('29', 'Selesaikan tagihan yang masih aktif terlebih dahulu.', 409);
            }

            return DB::table(self::TABLE)->insertOrIgnore([
                'merchant_ref' => $ref, 'owner_hash' => $owner, 'merchant_hash' => $this->merchant(),
                'nominal' => $amounts->nominal, 'fee_customer' => $amounts->customer, 'fee_merchant' => $amounts->merchant,
                'status' => 'creating', 'expired_at' => $expiry, 'created_at' => $start, 'updated_at' => $start,
            ]) === 1;
        });
        if (! $reserved) {
            if (! DB::table(self::TABLE)->where('merchant_ref', $ref)->where('owner_hash', $owner)->exists()) {
                throw new H2hException('29', 'Penerbitan sedang berjalan. Periksa ulang sebentar lagi.', 409);
            }

            return $ref;
        }

        try {
            $invoice = $this->gateway->create($ref, $amounts, $expiry->timestamp);
            $values = $this->confirmedInvoice($invoice);
        } catch (H2hException) {
            $values = ['status' => 'review'];
        }
        DB::table(self::TABLE)->where('merchant_ref', $ref)->where('status', 'creating')->update($values + ['updated_at' => now()]);

        return $ref;
    }

    private function confirmedInvoice(array $invoice): array
    {
        return [
            'status' => 'unpaid', 'reference' => $invoice['reference'],
            'payment_code' => Crypt::encryptString($invoice['code']),
            'expired_at' => Carbon::createFromTimestampUTC($invoice['expiry']),
        ];
    }

    private function owned(string $owner, string $ref): object
    {
        $row = DB::table(self::TABLE)->where('owner_hash', $owner)->where('merchant_hash', $this->merchant())
            ->where('merchant_ref', $ref)->first();
        abort_unless($row && $row->merchant_ref === $ref, 404);

        return $row;
    }

    private function amounts(object $row): DepositAmounts
    {
        return DepositAmounts::quote(DepositTariff::withoutFees(), TripaySandboxGateway::METHOD, (int) $row->nominal,
            (int) $row->fee_customer, (int) $row->fee_merchant, 0);
    }

    public function show(string $owner, string $ref): array
    {
        $row = $this->owned($owner, $ref);
        $expiry = Carbon::parse($row->expired_at);
        $expired = $expiry->isPast() && in_array($row->status, ['creating', 'review', 'unpaid'], true);
        $status = $expired ? 'expired' : $row->status;

        return $this->amounts($row)->memberSummary() + [
            'ref' => $row->merchant_ref, 'reference' => $row->reference, 'status' => $status,
            'until' => $expiry->timezone('Asia/Jakarta')->format('d/m/Y H:i:s'),
            'code' => $status === 'unpaid' ? Crypt::decryptString($row->payment_code) : null,
            'recoverable' => $status === 'review' && $row->reference === null,
            'callback' => $row->callback_at !== null,
        ];
    }

    public function refresh(string $owner, string $ref): void
    {
        $row = $this->owned($owner, $ref);
        $expiry = Carbon::parse($row->expired_at);
        if (! $expiry->isFuture()) {
            return;
        }
        if ($row->status === 'review' && $row->reference === null) {
            $invoice = $this->gateway->recover($ref, $this->amounts($row), $expiry->timestamp);
            DB::table(self::TABLE)->where('merchant_ref', $ref)->where('owner_hash', $owner)
                ->where('merchant_hash', $this->merchant())->where('status', 'review')
                ->whereNull('reference')->whereNull('paid_at')->whereNull('callback_at')->where('expired_at', '>', now())
                ->update($this->confirmedInvoice($invoice) + ['updated_at' => now()]);

            return;
        }
        if ($row->reference && $row->status === 'unpaid') {
            $data = $this->gateway->detail($row->reference, $ref, $this->amounts($row), $expiry->timestamp);
            if ($data['status'] !== 'UNPAID') {
                $this->apply($data, false);
            }
        }
    }

    /** Seperti callback produksi, cocokkan identitas dan nilai persis, tetapi hanya tabel simulasi yang dapat berubah. */
    public function apply(array $data, bool $callback = true): void
    {
        DB::transaction(function () use ($data, $callback) {
            $row = DB::table(self::TABLE)->where('merchant_ref', $data['merchant_ref'])->lockForUpdate()->first();
            if (! $row || $row->merchant_ref !== $data['merchant_ref'] || $row->merchant_hash !== $this->merchant()
                || $row->reference !== $data['reference'] || $data['payment_method_code'] !== TripaySandboxGateway::METHOD
                || ! $this->amounts($row)->matches($data, 'total_amount')) {
                throw new H2hException('23', 'Bukti tidak cocok.', 409);
            }
            $status = strtolower($data['status']);
            $paid = $data['paid_at'] ?? null;
            if (! in_array($status, ['paid', 'expired', 'failed', 'refund'], true)) {
                throw new H2hException('23', 'Status pembayaran tidak dikenal.', 409);
            }
            if ($status === 'paid') {
                if (is_string($paid) && ctype_digit($paid)) {
                    $paid = (int) $paid;
                }
                if (! is_int($paid) || $paid < Carbon::parse($row->created_at)->timestamp || $paid > now()->timestamp
                    || $paid >= Carbon::parse($row->expired_at)->timestamp) {
                    throw new H2hException('23', 'Waktu pembayaran tidak cocok.', 409);
                }
            }
            // Callback ganda setelah tenggat juga idempoten. Bukti terlambat tetap dalam tinjauan.
            $changes = [];
            if ($row->status === 'unpaid') {
                $changes['status'] = $status;
                if ($status === 'paid') {
                    $changes['paid_at'] = Carbon::createFromTimestampUTC($paid);
                    if (now()->gte(Carbon::parse($row->expired_at))) {
                        $changes['status'] = 'review';
                    }
                }
            } elseif ($row->status === 'review' && $row->paid_at !== null && $status === 'paid'
                && Carbon::parse($row->paid_at)->timestamp === $paid) {
                return;
            } elseif ($row->status !== $status || ($status === 'paid' && Carbon::parse($row->paid_at)->timestamp !== $paid)) {
                throw new H2hException('23', 'Status akhir pembayaran berbeda.', 409);
            }
            if ($callback && ! $row->callback_at) {
                $changes['callback_at'] = now();
            }
            if ($changes) {
                DB::table(self::TABLE)->where('merchant_ref', $row->merchant_ref)->update($changes + ['updated_at' => now()]);
            }
        }, 3);
    }
}
