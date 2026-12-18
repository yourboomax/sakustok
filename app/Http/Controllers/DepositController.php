<?php

namespace App\Http\Controllers;

use App\Http\Requests\DepositRequest;
use App\Http\Requests\TripayCallbackRequest;
use App\Services\Deposits\DepositService;
use Illuminate\Http\RedirectResponse;

class DepositController
{
    public function store(DepositRequest $request, DepositService $deposits): RedirectResponse
    {
        $url = $deposits->create($request->user(), $request->validated());

        return $url ? redirect()->away($url) : redirect()->route('dashboard')->with('notice', 'Saldo simulasi berhasil ditambahkan.');
    }

    public function callback(TripayCallbackRequest $request, DepositService $deposits): array
    {
        $deposits->callback($request->validated());

        return ['success' => true];
    }
}
