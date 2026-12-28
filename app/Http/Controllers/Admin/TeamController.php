<?php

namespace App\Http\Controllers\Admin;

use App\Services\AdminInvitations;
use App\Services\AdminNotifications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TeamController
{
    public function __construct(private readonly AdminInvitations $invitations) {}

    public function index(Request $request): View
    {
        return view('admin.team', $this->invitations->overview() + [
            'preferences' => AdminNotifications::preferences($request->user()->id),
        ]);
    }

    private function confirm(Request $request, array $rules = []): array
    {
        return $request->validate($rules + [
            'current_password' => ['required', 'string', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ], [
            'name.*' => 'Isi nama lengkap sepanjang 2 sampai 100 karakter.',
            'email.*' => 'Gunakan alamat email yang valid.',
            'current_password.*' => 'Masukkan kata sandi Anda.',
            'otp.*' => 'Masukkan enam angka dari autentikator Anda.',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->confirm($request, [
            'name' => ['required', 'string', 'min:2', 'max:100', 'not_regex:/[\pC<>]/u'],
            'email' => ['required', 'string', 'max:254', 'email:filter'],
        ]);

        return to_route('admin.team.index')->with('notice', $this->invitations->request($request->user(), $data));
    }

    public function approve(Request $request, int $invitation): RedirectResponse
    {
        $notice = $this->invitations->approve($request->user(), $invitation, $this->confirm($request));

        return to_route('admin.team.index')->with('notice', $notice);
    }

    public function revoke(Request $request, int $invitation): RedirectResponse
    {
        $this->invitations->revoke($request->user(), $invitation, $this->confirm($request));

        return to_route('admin.team.index')->with('notice', 'Undangan dibatalkan. Kode tidak dapat digunakan lagi.');
    }
}
