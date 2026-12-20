<?php

namespace App\Http\Controllers\Api;

use App\Actions\MemberPanel;
use App\Http\Requests\CreateCredentialRequest;
use App\Http\Requests\RevokeCredentialRequest;
use App\Services\CredentialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CredentialController
{
    public function index(Request $request, MemberPanel $panel): Response
    {
        return response()->view('api.credentials', $panel->integration($request->user()))->header('Cache-Control', 'no-store');
    }

    public function store(CreateCredentialRequest $request, CredentialService $service, MemberPanel $panel): Response
    {
        $issued = $service->issue($request->user(), $request->validated('mode'),
            $request->validated('ip_whitelist') ?? [], $request->validated('webhook_url'), $request->ip());

        return response()->view('api.credentials', ['issued' => $issued, ...$panel->integration($request->user())])
            ->header('Cache-Control', 'no-store');
    }

    public function destroy(RevokeCredentialRequest $request, string $mode, CredentialService $service): RedirectResponse
    {
        $credential = $service->revoke(
            $request->user(),
            $mode,
            $request->validated('reason'),
            $request->ip(),
        );
        $label = $mode === 'sandbox' ? 'Sandbox' : 'Produksi';
        $message = $credential->wasChanged('revoked_at')
            ? "API key {$label} telah dicabut."
            : "API key {$label} sudah dicabut sebelumnya.";

        return redirect()->route('credentials.index')
            ->with('status', $message)
            ->header('Cache-Control', 'no-store');
    }
}
