<?php

namespace App\Actions;

use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;

class MemberPanel
{
    public function overview(User $user, CatalogService $catalog, WalletService $wallet): array
    {
        $products = $catalog->products('production');
        $category = request()->query('layanan');
        $selected = collect($products)->first(fn ($product) => $product['sku'] === request()->query('sku') && $product['status'] === 'active');
        $initialBrand = $selected['brand'] ?? collect($products)->first(fn ($product) => $category && $product['category'] === $category && $product['status'] === 'active')['brand'] ?? '';

        return [
            'ordersEnabled' => TradingMode::ordersEnabled(),
            'depositsEnabled' => TradingMode::depositsEnabled(),
            'minimum' => app(AdminOperations::class)->settings()['min_deposit'],
            'balance' => $wallet->amount($user->id),
            'products' => $products,
            'initialBrand' => $initialBrand,
            'initialSku' => $selected['sku'] ?? '',
            'orders' => Transaction::where('user_id', $user->id)->where('mode', 'production')->latest('id')->paginate(10),
            'deposits' => Deposit::where('user_id', $user->id)->latest('id')->limit(10)->get(),
            'mutations' => BalanceMutation::where('user_id', $user->id)->latest('id')->limit(10)->get(),
        ];
    }

    public function integration(User $user): array
    {
        return [
            'credentials' => $user->apiCredentials()->get()->keyBy('mode'),
            'requests' => DB::table('api_logs')->where('user_id', $user->id)->latest('id')->limit(10)->get(),
            'deliveries' => DB::table('webhook_deliveries')->join('transactions', 'transactions.id', '=', 'transaction_id')
                ->where('transactions.user_id', $user->id)->latest('webhook_deliveries.id')->limit(10)
                ->get(['ref_id', 'attempt', 'http_status', 'delivered_at']),
        ];
    }
}
