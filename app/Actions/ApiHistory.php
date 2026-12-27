<?php

namespace App\Actions;

use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\H2hException;
use App\Services\TradingMode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/** Riwayat untuk rekonsiliasi reseller lewat API. Selalu terbatas pada akun dan mode kunci yang dipakai. */
final class ApiHistory
{
    public const LIMIT = 50;

    public function orders(User $user, string $mode, array $filters): array
    {
        $query = Transaction::with(['product:id,category_id', 'product.category:id,type'])->where('user_id', $user->id)->where('mode', $mode)
            ->where('environment', $mode === 'sandbox' ? 'sandbox' : TradingMode::current())
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['sku'] ?? null, fn ($query, $sku) => $query->where('sku', $sku));

        return $this->page($query, 'orders', $user, $mode, $filters, fn ($rows) => $rows->map(fn (Transaction $order) => $order->memberData())->all());
    }

    public function mutations(User $user, string $mode, array $filters): array
    {
        if ($mode === 'sandbox') {
            // Saldo sandbox tetap dan tidak mempunyai mutasi.
            return ['data' => [], 'meta' => ['mode' => $mode, 'count' => 0, 'next_cursor' => null]];
        }
        $query = BalanceMutation::where('user_id', $user->id)
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type));

        return $this->page($query, 'mutations', $user, $mode, $filters, function ($rows) use ($user) {
            $refs = Transaction::where('user_id', $user->id)
                ->whereKey($rows->where('reference_type', 'transaction')->pluck('reference_id')->unique())->pluck('ref_id', 'id');

            return $rows->map(fn (BalanceMutation $row) => [
                'type' => $row->type, 'label' => BalanceMutation::LABELS[$row->type] ?? $row->type,
                'amount' => $row->amount, 'balance_after' => $row->balance_after,
                'ref_id' => $row->reference_type === 'transaction' ? $refs->get($row->reference_id) : null,
                'created_at' => $row->created_at->toIso8601String(),
            ])->all();
        });
    }

    private function page(Builder $query, string $list, User $user, string $mode, array $filters, callable $present): array
    {
        $scope = [$list, $user->id, $mode];
        $limit = (int) ($filters['limit'] ?? self::LIMIT);
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->utc());
        }
        if (isset($filters['until'])) {
            $query->where('created_at', '<', Carbon::parse($filters['until'], 'Asia/Jakarta')->startOfDay()->addDay()->utc());
        }
        if (isset($filters['cursor'])) {
            $query->where('id', '<', $this->position($filters['cursor'], $scope));
        }
        $rows = $query->latest('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return ['data' => $present($rows), 'meta' => [
            'mode' => $mode, 'count' => $rows->count(),
            // Nomor baris internal menunjukkan volume seluruh platform, jadi posisinya dienkripsi.
            'next_cursor' => $more ? Crypt::encryptString(json_encode([...$scope, $rows->last()->id], JSON_THROW_ON_ERROR)) : null,
        ]];
    }

    private function position(string $cursor, array $scope): int
    {
        try {
            $data = json_decode(Crypt::decryptString($cursor), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_array($data) || count($data) !== 4 || array_slice($data, 0, 3) !== $scope || ! is_int($data[3])) {
            throw new H2hException('23', 'Cursor tidak valid. Mulai lagi tanpa cursor.');
        }

        return $data[3];
    }
}
