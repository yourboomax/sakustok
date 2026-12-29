<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\AdminAccountRequest;
use App\Services\AdminAccounts;
use App\Services\AdminNotifications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TeamController
{
    public function __construct(private readonly AdminAccounts $accounts) {}

    public function index(Request $request): View
    {
        return view('admin.team', $this->accounts->overview() + [
            'preferences' => AdminNotifications::preferences($request->user()->id),
        ]);
    }

    public function store(AdminAccountRequest $request): RedirectResponse
    {
        $this->accounts->create($request->user(), $request->validated());

        return to_route('admin.team.index')->with('notice', 'Akun admin dibuat. Bagikan alamat masuk privat dan sandi melalui saluran aman.');
    }
}
