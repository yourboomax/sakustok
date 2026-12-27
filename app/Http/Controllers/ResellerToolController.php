<?php

namespace App\Http\Controllers;

use App\Services\ResellerTools;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ResellerToolController extends Controller
{
    public function __construct(private ResellerTools $tools) {}

    public function guide(Request $request): View
    {
        return view('member.guide', $this->tools->guide($request->user()));
    }

    public function calculator(Request $request): View
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:64'], 'sku' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'channel' => ['nullable', 'in:api,panel'], 'markup' => ['nullable', 'string', 'max:6'],
            'fee' => ['nullable', 'integer', 'between:0,1000000000'], 'quantity' => ['nullable', 'integer', 'between:1,10000'],
            'round' => ['nullable', 'in:1,100,500,1000'],
        ], ['fee.*' => 'Periksa biaya per pesanan.', 'quantity.*' => 'Isi jumlah pesanan antara 1 dan 10.000.']);

        return view('member.calculator', $this->tools->calculator($request->user(), $input));
    }

    public function reminder(Request $request): View
    {
        return view('member.reminder', $this->tools->balanceReminder($request->user()));
    }

    public function saveReminder(Request $request): RedirectResponse
    {
        $input = $request->validate(['threshold' => ['required', 'integer', 'min:1', 'max:999999999999']],
            ['threshold.*' => 'Isi batas saldo dalam rupiah bulat, minimal Rp1 dan maksimal 12 angka.']);
        $this->tools->saveReminder($request->user(), (int) $input['threshold']);

        return to_route('tools.balance')->with('notice', 'Batas pengingat saldo tersimpan.');
    }

    public function clearReminder(Request $request): RedirectResponse
    {
        $this->tools->saveReminder($request->user(), null);

        return to_route('tools.balance')->with('notice', 'Pengingat saldo dinonaktifkan.');
    }
}
