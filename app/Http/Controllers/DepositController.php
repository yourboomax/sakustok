<?php

namespace App\Http\Controllers;

use App\Actions\MemberPanel;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\DepositStatusRequest;
use App\Http\Requests\TripayCallbackRequest;
use App\Models\Deposit;
use App\Services\Deposits\BinanceReview;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\DepositTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DepositController
{
    public function create(Request $request, MemberPanel $panel): View
    {
        return view('member.deposit', $panel->deposit($request->user()));
    }

    public function history(Request $request, MemberPanel $panel): View
    {
        return view('member.deposits', ['deposits' => $panel->deposits($request->user())]);
    }

    public function preview(DepositRequest $request, DepositService $deposits): JsonResponse
    {
        return response()->json($deposits->preview($request->user(), $request->validated()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(DepositRequest $request, DepositService $deposits, DepositTracker $tracker): RedirectResponse|View|JsonResponse
    {
        if (! $request->filled('quote')) {
            return view('member.deposit-review', ['summary' => $deposits->preview($request->user(), $request->validated())]);
        }
        $bill = $deposits->create($request->user(), $request->validated());

        return $request->expectsJson()
            ? response()->json($tracker->popup($request->user(), $bill->id), 201)->header('Cache-Control', 'private, no-store')
            : redirect()->route('deposits.show', $bill);
    }

    public function show(Request $request, int $deposit, DepositTracker $tracker): View
    {
        return view('member.deposit-invoice', $tracker->invoice($request->user(), $deposit));
    }

    public function statuses(DepositStatusRequest $request, DepositTracker $tracker): JsonResponse
    {
        return response()->json($tracker->watch($request->user(), $request->validated('ids')))
            ->header('Cache-Control', 'no-store, private');
    }

    public function continue(Request $request, Deposit $deposit, DepositService $deposits, DepositTracker $tracker): RedirectResponse|JsonResponse
    {
        $bill = $deposits->reopen($request->user(), $deposit);

        return $request->expectsJson()
            ? response()->json($tracker->popup($request->user(), $bill->id))->header('Cache-Control', 'private, no-store')
            : redirect()->route('deposits.show', $bill);
    }

    public function wallet(Request $request, Deposit $deposit, DepositService $deposits): RedirectResponse
    {
        return redirect()->away($deposits->walletCheckout($request->user(), $deposit));
    }

    public function proof(Request $request, int $deposit, BinanceReview $review, DepositTracker $tracker): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['binance_reference' => ['required', 'string', 'min:6', 'max:120']], [
            'binance_reference.*' => 'Isi Order ID atau TxID Binance Pay yang benar.',
        ]);
        $bill = $review->submit($request->user(), $deposit, $data['binance_reference']);

        return $request->expectsJson()
            ? response()->json($tracker->popup($request->user(), $bill->id))->header('Cache-Control', 'private, no-store')
            : redirect()->route('deposits.show', $bill);
    }

    public function callback(TripayCallbackRequest $request, DepositService $deposits): array
    {
        $deposits->callback($request->validated());

        return ['success' => true];
    }
}
