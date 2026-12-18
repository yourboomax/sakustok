<?php

namespace App\Http\Controllers\Api;

use App\Actions\MemberPanel;
use App\Http\Requests\CreateCredentialRequest;
use App\Services\CredentialService;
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
            $request->validated('ip_whitelist') ?? [], $request->validated('webhook_url'));

        return response()->view('api.credentials', ['issued' => $issued, ...$panel->integration($request->user())])
            ->header('Cache-Control', 'no-store');
    }
}
