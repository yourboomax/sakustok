<?php

namespace App\Http\Controllers\Api;

use App\Actions\MemberPanel;
use App\Http\Requests\CreateCredentialRequest;
use App\Http\Requests\RevokeCredentialRequest;
use App\Http\Requests\UpdateCredentialRequest;
use App\Services\CredentialService;
use App\Services\WebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class CredentialController
{
    public function index(Request $request, MemberPanel $panel): Response
    {
        return response()->view('api.credentials', $panel->integration($request->user()))->header('Cache-Control', 'no-store');
    }

    public function store(CreateCredentialRequest $request, CredentialService $service, MemberPanel $panel): Response
    {
        $issued = $service->issue($request->user(), $request->validated('mode'),
            $request->validated('ip_whitelist') ?? [], $request->validated('webhook_url'), $request->ip(), $request->validated('version'));

        return response()->view('api.credentials', ['issued' => $issued, ...$panel->integration($request->user())])
            ->header('Cache-Control', 'no-store');
    }

    public function update(UpdateCredentialRequest $request, CredentialService $service, string $mode): RedirectResponse
    {
        $service->updateConnection($request->user(), $mode, $request->validated('ip_whitelist') ?? [],
            $request->validated('webhook_url'), $request->validated('version'), $request->ip());

        return redirect()->route('credentials.index', ['mode' => $mode])->with('status', 'Pengaturan tersimpan. API key dan secret tetap sama.')
            ->header('Cache-Control', 'no-store');
    }

    public function resendWebhook(Request $request, int $delivery, WebhookService $service): RedirectResponse
    {
        if (! $service->resend($delivery, $request->user()->id)) {
            throw ValidationException::withMessages(['webhook' => 'Callback ini tidak bisa dikirim ulang: sudah diterima, sedang dikirim, atau bukan milik akun Anda.']);
        }

        return back()->with('notice', 'Pengiriman callback dijadwalkan ulang.');
    }

    public function destroy(RevokeCredentialRequest $request, string $mode, CredentialService $service): RedirectResponse
    {
        $credential = $service->revoke(
            $request->user(),
            $mode,
            $request->validated('reason'),
            $request->ip(),
        );
        $label = $mode === 'sandbox' ? 'Development' : 'Production';
        $message = $credential->wasChanged('revoked_at')
            ? "API key {$label} telah dicabut."
            : "API key {$label} sudah dicabut sebelumnya.";

        return redirect()->route('credentials.index')
            ->with('status', $message)->with('credential_mode', $mode)
            ->header('Cache-Control', 'no-store');
    }
}
