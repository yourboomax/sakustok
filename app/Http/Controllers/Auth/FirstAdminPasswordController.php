<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Admin\AdminAccountRequest;
use App\Services\AdminAccounts;
use App\Services\AdminEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

final class FirstAdminPasswordController
{
    public function create(AdminAccounts $accounts): Response
    {
        $available = $accounts->hasPendingSetup();

        return response()->view('auth.first-admin-password', compact('available'), $available ? 200 : 410);
    }

    public function store(AdminAccountRequest $request, AdminAccounts $accounts): RedirectResponse
    {
        $input = $request->validated();
        $passwordLogin = $accounts->setFirstPassword($input);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('private.create', ['entry' => AdminEntry::segment()])
            ->with('admin_login_email', strtolower(trim($input['email'])))
            ->with('status', $passwordLogin
                ? 'Sandi tersimpan. Simpan alamat masuk admin ini. Masukkan sandi baru Anda untuk membuka panel tanpa 2FA.'
                : 'Sandi tersimpan. Simpan alamat masuk admin ini. Masuk dengan sandi baru Anda, lalu pasang autentikator.');
    }
}
