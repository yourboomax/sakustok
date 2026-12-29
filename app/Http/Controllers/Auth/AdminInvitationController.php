<?php

namespace App\Http\Controllers\Auth;

use App\Services\AdminEntry;
use App\Services\AdminInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

final class AdminInvitationController
{
    public function __invoke(Request $request, AdminInvitations $invitations): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'string', 'max:254', 'email:filter'],
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{40}$/D'],
            'password' => ['bail', 'required', 'string', 'confirmed', 'min:14', 'max:72',
                function ($attribute, $value, $fail) {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Gunakan kata sandi maksimal 72 byte tanpa karakter kontrol.');
                    }
                }, Password::defaults()],
        ], [
            'email.*' => 'Masukkan email yang menerima undangan.',
            'code.*' => 'Salin kode lengkap dari email undangan.',
            'password.confirmed' => 'Kedua kata sandi harus sama.',
            'password.*' => 'Gunakan kata sandi baru minimal 14 karakter dengan huruf dan angka, maksimal 72 byte.',
        ]);
        $invitations->redeem($input);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('private.create', ['entry' => AdminEntry::segment()])
            ->with('status', 'Akun admin siap. Simpan alamat halaman ini. Masuk dengan email undangan dan kata sandi yang baru Anda buat, lalu pasang autentikator.');
    }
}
