<?php

namespace App\Http\Controllers;

use App\Actions\MemberPanel;
use App\Http\Requests\DepositRequest;
use App\Http\Requests\TripayCallbackRequest;
use App\Models\Deposit;
use App\Services\Deposits\DepositService;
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

    public function store(DepositRequest $request, DepositService $deposits): RedirectResponse
    {
        $url = $deposits->create($request->user(), $request->validated());

        return $url ? redirect()->away($url) : redirect()->route('deposits.history')->with('notice', 'Deposit tercatat.');
    }

    public function continue(Request $request, Deposit $deposit, DepositService $deposits): RedirectResponse
    {
        return redirect()->away($deposits->checkoutUrl($request->user(), $deposit));
    }

    public function callback(TripayCallbackRequest $request, DepositService $deposits): array
    {
        $deposits->callback($request->validated());

        return ['success' => true];
    }
}
