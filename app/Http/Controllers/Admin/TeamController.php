<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\AdminInvitationRequest;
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

    public function store(AdminInvitationRequest $request): RedirectResponse
    {
        $notice = $this->invitations->request($request->user(), $request->validated());

        return to_route('admin.team.index')->with('notice', $notice);
    }

    public function notify(AdminInvitationRequest $request, int $invitation): RedirectResponse
    {
        $notice = $this->invitations->notifyPending($request->user(), $invitation, $request->validated());

        return to_route('admin.team.index')->with('notice', $notice);
    }

    public function approve(AdminInvitationRequest $request, int $invitation): RedirectResponse
    {
        $notice = $this->invitations->approve($request->user(), $invitation, $request->validated());

        return to_route('admin.team.index')->with('notice', $notice);
    }

    public function revoke(AdminInvitationRequest $request, int $invitation): RedirectResponse
    {
        $this->invitations->revoke($request->user(), $invitation, $request->validated());

        return to_route('admin.team.index')->with('notice', 'Undangan dibatalkan. Kode tidak dapat digunakan lagi.');
    }
}
