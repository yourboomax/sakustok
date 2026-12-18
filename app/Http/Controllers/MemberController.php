<?php

namespace App\Http\Controllers;

use App\Actions\MemberPanel;
use App\Http\Requests\OrderRequest;
use App\Services\CatalogService;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberController
{
    public function index(Request $request, MemberPanel $panel, CatalogService $catalog, WalletService $wallet): View
    {
        return view('dashboard', $panel->overview($request->user(), $catalog, $wallet));
    }

    public function order(OrderRequest $request, TransactionService $transactions): RedirectResponse
    {
        $order = $transactions->create($request->user(), $request->validated(), 'production', 'panel');

        return redirect()->route('dashboard')->with('notice', 'Pesanan '.$order->ref_id.' tercatat. Periksa status di riwayat.');
    }
}
