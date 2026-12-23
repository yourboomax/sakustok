<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use App\Services\AccountMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(RegisterRequest $request, AccountMail $mail): RedirectResponse
    {
        $user = new User;
        $user->forceFill([
            'name' => $request->validated('name'), 'email' => $request->validated('email'),
            'whatsapp' => $request->validated('whatsapp'), 'password' => $request->validated('password'),
            'terms_accepted_at' => now(),
        ])->save();

        $sent = $mail->registered($user);

        Auth::login($user);
        $request->session()->regenerate();

        if (! $sent) {
            return redirect()->route('verification.notice')->with('status', 'verification-send-failed');
        }

        return redirect(route('dashboard', absolute: false));
    }
}
