<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionService
{
    public function __construct(private WalletService $wallet, private CatalogService $catalog) {}

    public function find(User $user, string $ref, string $mode): Transaction
    {
        $transaction = Transaction::where('user_id', $user->id)->where('ref_id', $ref)->where('mode', $mode)
            ->where('environment', $mode === 'sandbox' ? 'sandbox' : TradingMode::current())->first();
        if (! $transaction || $transaction->ref_id !== $ref) {
            throw new H2hException('25', 'Transaksi tidak ditemukan.', 404);
        }

        return $transaction;
    }

    public function create(User $user, array $input, string $mode = 'production', string $channel = 'api', ?ApiOrderAccess $access = null): Transaction
    {
        if (! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('23', 'Mode transaksi tidak diizinkan.', 403);
        }
        if ($user->isFrozen() || ! $user->hasVerifiedEmail()) {
            throw new H2hException('13', 'Akun tidak dapat melakukan transaksi.', 403);
        }
        $identity = ['user_id' => $user->id, 'ref_id' => $input['ref_id']];
        $order = [
            ...$identity, 'mode' => $mode, 'sku' => $input['sku'],
            'destination' => $input['destination'], 'zone' => $input['zone'] ?? null,
        ];
        $existing = Transaction::where($identity)->first();
        if ($existing) {
            return $this->replay($existing, $order);
        }
        if ($mode !== 'sandbox' && ! TradingMode::ordersEnabled()) {
            throw new H2hException('22', 'Pembelian belum tersedia.', 503);
        }
        $productId = $this->catalog->product($order['sku'], $mode)->id;
        try {
            return DB::transaction(function () use ($productId, $input, $order, $channel, $access) {
                // Urutan kunci: akun, kredensial API, produk, harga, seller, lalu reservasi dan saldo.
                $account = ActiveAccount::lock($order['user_id']);
                if ($access && $account->role !== 'member') {
                    throw new H2hException('13', 'Akses API ditolak.', 401);
                }
                $access?->lock($order['user_id'], $order['mode']);
                $product = $this->catalog->lockForOrder($productId, $order['sku'], $order['mode']);
                if ($product->needs_zone !== ($order['zone'] !== null)) {
                    throw new H2hException('23', $product->needs_zone ? 'Zone ID wajib diisi.' : 'Produk ini tidak menggunakan Zone ID.');
                }
                $price = $product->price->price;
                if (isset($input['max_price']) && ($price > (int) $input['max_price'] || ($channel === 'panel' && $price !== (int) $input['max_price']))) {
                    throw new H2hException('22', 'Harga berubah. Periksa kembali sebelum memesan.');
                }
                $maxCost = $price - max(0, $product->price->min_margin);
                $seller = $product->sellers->first(fn ($seller) => $seller->cost <= $maxCost);
                if (! $seller) {
                    throw new H2hException('22', 'Produk sedang tidak tersedia.');
                }
                $transaction = Transaction::create([
                    ...$order, 'trx_id' => 'SKS'.Str::ulid(), 'product_id' => $product->id,
                    'environment' => $product->environment, 'channel' => $channel, 'price' => $price,
                    'cost' => $seller->cost, 'max_cost' => $maxCost, 'status' => 'pending',
                    'sn' => null, 'message' => 'Transaksi sedang diproses.',
                ]);
                if ($order['mode'] === 'production') {
                    $this->wallet->purchase($transaction);
                }
                ProcessTransaction::dispatch($transaction->id)->onQueue('transactions')->afterCommit();

                return $transaction;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Transaction::where($identity)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replay($existing, $order);
        }
    }

    private function replay(Transaction $existing, array $order): Transaction
    {
        if ($existing->environment !== ($order['mode'] === 'sandbox' ? 'sandbox' : TradingMode::current())
            || $existing->only(array_keys($order)) !== $order) {
            throw new H2hException('24', 'ref_id sudah dipakai dengan data berbeda.', 409);
        }

        return $existing;
    }
}
