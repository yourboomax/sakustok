<?php

namespace App\Http\Controllers\Admin;

use App\Models\Deposit;
use App\Services\ApprovalService;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\BinanceRate;
use App\Services\Deposits\BinanceReview;
use App\Services\Deposits\BinanceSettings;
use App\Services\TradingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class BinanceController
{
    public function index(Request $request): View
    {
        $request->validate(['invoice' => ['nullable', 'integer', 'min:1']]);
        $bills = Deposit::with('user:id,name,email')->where('method', BinancePay::METHOD)
            ->where('environment', TradingMode::guard())->whereNotNull('manual_submitted_at')
            ->when($request->integer('invoice'), fn ($q, $id) => $q->whereKey($id))
            ->orderByRaw("CASE WHEN status = 'unpaid' THEN 0 ELSE 1 END")->latest('manual_submitted_at')
            ->latest('id')->paginate(15)->withQueryString();

        return view('admin.binance', compact('bills') + ['options' => BinanceSettings::forAdmin($request->user())]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $values = $request->validate([
            'paused' => ['required', 'boolean'], 'minutes' => ['required', 'integer', 'min:5', 'max:180'],
            'spread' => ['required', 'string', 'max:6'], 'reason' => ['required', 'string', 'min:5', 'max:200'],
            'password' => ['required', 'current_password'], 'pay_id' => ['prohibited'], 'members' => ['prohibited'],
        ]);
        BinanceSettings::save($request->user(), $request->boolean('paused'), (int) $values['minutes'], $values['spread'], $values['reason']);

        return back()->with('notice', 'Pengaturan Binance Pay disimpan. Tagihan yang sudah terbit tetap mengikuti rincian awal.');
    }

    public function refresh(BinanceRate $rate): RedirectResponse
    {
        return $rate->refresh()
            ? back()->with('notice', 'Kurs USDT telah diperbarui.')
            : back()->withErrors(['rate' => 'Kurs belum dapat diperbarui. Tunggu 30 detik lalu coba lagi.']);
    }

    public function propose(Request $request, int $deposit, ApprovalService $approvals): RedirectResponse
    {
        $data = $request->validate([
            'result' => ['required', 'in:paid,failed'], 'receipt' => ['required_if:result,paid', 'nullable', 'string', 'min:6', 'max:100'],
            'reason' => ['required', 'string', 'min:5', 'max:200'], 'password' => ['required', 'current_password'],
            'otp' => ['required', 'string', 'max:10'], 'request_id' => ['required', 'uuid'],
        ], ['receipt.*' => 'Masukkan ID penerimaan dari riwayat resmi Binance Pay.']);
        $approvals->propose($request->user(), BinanceReview::ACTION, $deposit, [
            'result' => $data['result'], 'receipt' => $data['receipt'] ?? null,
        ], $data['reason'], $data['request_id'], $data['otp']);

        return redirect()->route('admin.approvals.index')->with('notice', 'Verifikasi Binance Pay diajukan. Menunggu admin kedua.');
    }
}
