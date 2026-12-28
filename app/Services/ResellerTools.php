<?php

namespace App\Services;

use App\Models\ApiCredential;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ResellerTools
{
    public function __construct(private CatalogService $catalog, private WalletService $wallet) {}

    public function guide(User $member): array
    {
        $modes = ApiCredential::where('user_id', $member->id)->whereNull('revoked_at')->pluck('mode');

        return [
            'member' => $member,
            'funded' => $this->wallet->amount($member->id) > 0,
            'sandbox' => $modes->contains('sandbox'),
            'production' => $modes->contains('production'),
        ];
    }

    public function calculator(User $user, array $input): array
    {
        $channel = $input['channel'] ?? 'api';
        $special = $channel === 'api' && $user->isSpecial();
        $terms = [
            'markup' => $input['markup'] ?? '5', 'fee' => (int) ($input['fee'] ?? 0),
            'quantity' => (int) ($input['quantity'] ?? 1), 'round' => (int) ($input['round'] ?? 100),
            'channel' => $channel,
        ];
        $points = H2hPricing::points($terms['markup']);
        $search = $input['q'] ?? null;
        $selected = $input['sku'] ?? null;
        $base = ['special' => $special];
        $products = $this->catalog->paginate('production', $base + ['q' => $search], 8);
        $product = $selected ? ($this->catalog->products('production', $base + ['sku' => $selected, 'limit' => 1])[0] ?? null) : null;
        if ($selected && (! $product || strcasecmp($product['sku'], $selected) !== 0)) {
            throw new H2hException('21', 'SKU tidak ditemukan. Pilih produk dari hasil pencarian.');
        }

        $units = null;
        if (isset($product['min_qty'])) {
            $units = (int) ($input['units'] ?? max($product['min_qty'], min(1000, $product['max_qty'])));
            if ($units < $product['min_qty'] || $units > $product['max_qty']) {
                throw new H2hException('23', 'Jumlah unit per pesanan di luar batas layanan.');
            }
        }
        $quote = null;
        if ($product && $product['price'] > 0 && $product['price'] <= 10_000_000_000) {
            $cost = H2hPricing::line($product['price'], $units);
            if ($cost > H2hPricing::MAX_PRICE) {
                throw new H2hException('23', 'Total melebihi batas transaksi. Kurangi jumlah unit.');
            }
            $step = $terms['round'];
            $quantity = $terms['quantity'];
            $fee = $terms['fee'];
            if (! in_array($step, [1, 100, 500, 1000], true) || $quantity < 1 || $quantity > 10000 || $fee < 0 || $fee > 1000000000) {
                throw new H2hException('23', 'Periksa pembulatan, jumlah pesanan, dan biaya.');
            }
            // Harga beli di sini hanya harga member untuk kanal ini. Tidak pernah memakai modal pemasok.
            $target = H2hPricing::price($cost, 0, $points) + $fee;
            $sale = intdiv($target + $step - 1, $step) * $step;
            $profit = $sale - $cost - $fee;
            $quote = [
                'sale' => $sale, 'profit' => $profit, 'total_profit' => $profit * $quantity,
                'spending' => $cost * $quantity, 'revenue' => $sale * $quantity,
                'shortage' => max(0, $cost * $quantity - $this->wallet->amount($user->id)),
            ];
        }

        return compact('channel', 'special', 'terms', 'products', 'product', 'units', 'quote', 'search');
    }

    public function balanceReminder(User $user): array
    {
        $start = now('Asia/Jakarta')->startOfDay()->subDays(6)->utc();
        $spent = (int) Transaction::where('user_id', $user->id)->where('status', 'success')
            ->where('mode', 'production')->where('environment', TradingMode::guard())
            ->where('created_at', '>=', $start)->sum(DB::raw(Transaction::NET_PRICE));
        $balance = $this->wallet->amount($user->id);
        $threshold = $user->low_balance_threshold;

        return [
            'balance' => $balance, 'threshold' => $threshold,
            'spent' => $spent, 'daily' => intdiv($spent, 7) + ($spent % 7 ? 1 : 0),
            'low' => self::lowBalance($user, $balance),
        ];
    }

    public static function lowBalance(User $user, int $amount): bool
    {
        return $user->role === 'member' && $user->low_balance_threshold !== null && $amount <= $user->low_balance_threshold;
    }

    public function saveReminder(User $user, ?int $amount): void
    {
        if ($amount !== null && ($amount < 1 || $amount > 999999999999)) {
            throw new H2hException('23', 'Masukkan nominal pengingat dalam rupiah bulat.');
        }
        DB::transaction(function () use ($user, $amount) {
            $member = User::lockForUpdate()->findOrFail($user->id);
            MemberNetwork::ensureActive($member);
            $member->forceFill(['low_balance_threshold' => $amount])->save();
        }, 3);
    }
}
