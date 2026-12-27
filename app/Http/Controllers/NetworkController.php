<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MemberNetwork;
use App\Services\SecurityPin;
use App\Services\WalletService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class NetworkController extends Controller
{
    public function __construct(private MemberNetwork $network) {}

    public function index(Request $request): View
    {
        $request->validate(['q' => ['nullable', 'string', 'max:60']]);
        $member = $request->user();

        return view('member.network', [
            'parent' => $this->network->sponsor($member->id),
            'children' => $this->network->downlines($member->id, $request->input('q'))->paginate(15)->withQueryString(),
            'canSend' => WalletService::transfersEnabled() && $member->hasPremium(),
        ]);
    }

    public function preview(Request $request): View
    {
        $input = $request->validate(['partner_code' => ['required', 'string', 'size:16', 'alpha_num:ascii']]);
        $sponsor = $this->network->invitation($request->user(), $input['partner_code']);

        return view('member.invitation', ['sponsor' => $sponsor, 'code' => $input['partner_code']]);
    }

    public function join(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'partner_code' => ['required', 'string', 'size:16', 'alpha_num:ascii'],
            'sponsor_id' => ['required', 'integer', 'min:1'], 'consent' => ['accepted'],
        ]);
        $this->network->join($request->user(), $input['partner_code'], (int) $input['sponsor_id']);

        return to_route('network.index')->with('notice', 'Akun Anda sudah terhubung sebagai downline.');
    }

    public function leave(Request $request): RedirectResponse
    {
        $input = $request->validate(['sponsor_id' => ['required', 'integer', 'min:1'], 'password' => ['required', 'current_password']]);
        $this->network->leave($request->user(), (int) $input['sponsor_id']);

        return to_route('network.index')->with('notice', 'Hubungan downline sudah dilepas.');
    }

    public function changePin(Request $request, SecurityPin $pin): RedirectResponse
    {
        $input = $request->validate([
            'pin' => ['required', 'string', 'digits:6', 'confirmed'],
            'current_pin' => ['nullable', 'string', 'digits:6'],
            'current_password' => ['required', 'string', 'max:255'],
            'otp' => ['nullable', 'string', 'digits:6'],
        ], ['pin.confirmed' => 'Konfirmasi PIN belum cocok.', 'pin.digits' => 'PIN harus terdiri dari enam angka.']);
        $pin->set($request->user(), $input);

        return to_route('pin.edit')->with('notice', 'PIN keamanan tersimpan.');
    }

    public function premium(Request $request, User $member): RedirectResponse
    {
        $input = $request->validate([
            'enabled' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:200'],
            'password' => ['required', 'current_password'],
        ]);
        $this->network->setAccess($request->user(), $member, (bool) $input['enabled'], $input['reason']);

        return back()->with('notice', 'Akses Premium diperbarui. Level harga tidak berubah.');
    }
}
