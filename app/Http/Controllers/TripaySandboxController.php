<?php

namespace App\Http\Controllers;

use App\Http\Requests\TripaySandboxCallbackRequest;
use App\Services\Deposits\TripaySandbox;
use App\Services\H2hException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TripaySandboxController extends Controller
{
    public function __construct(private TripaySandbox $sandbox) {}

    public function invite(Request $request): RedirectResponse
    {
        $this->sandbox->invite($request);

        return redirect()->route('tripay.sandbox.index');
    }

    public function index(Request $request): View|RedirectResponse
    {
        $owner = $this->sandbox->owner($request);
        if ($owner === null) {
            return redirect()->guest(route('login'));
        }
        if ($ref = $this->sandbox->active($owner)) {
            return redirect()->route('tripay.sandbox.show', $ref);
        }

        return view('member.tripay-sandbox', $this->sandbox->options());
    }

    private function owner(Request $request): string
    {
        return $this->sandbox->owner($request) ?? abort(403);
    }

    public function review(Request $request): View
    {
        $owner = $this->owner($request);
        $data = $request->validate([
            'amount' => ['required', 'integer', Rule::in(TripaySandbox::AMOUNTS)],
            'method' => ['required', 'string', 'regex:/\A[A-Z][A-Z0-9_]{1,39}\z/'],
        ], ['method.*' => 'Pilih metode pembayaran yang tersedia.']);

        return view('member.tripay-sandbox', ['review' => $this->sandbox->preview($owner, $data['method'], (int) $data['amount'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $owner = $this->owner($request);
        $data = $request->validate([
            'quote' => ['required', 'string', 'max:4096'], 'terms' => ['accepted'],
            'amount' => ['missing'], 'method' => ['missing'], 'user_id' => ['missing'],
        ]);
        try {
            $ref = $this->sandbox->issue($owner, $data['quote']);
        } catch (H2hException $error) {
            return redirect()->route('tripay.sandbox.index')->withErrors(['sandbox' => $error->getMessage()]);
        }

        return redirect()->route('tripay.sandbox.show', $ref);
    }

    public function show(Request $request, string $ref): View
    {
        return view('member.tripay-sandbox', ['bill' => $this->sandbox->show($this->owner($request), $ref)]);
    }

    public function refresh(Request $request, string $ref): RedirectResponse
    {
        $this->sandbox->refresh($this->owner($request), $ref);

        return redirect()->route('tripay.sandbox.show', $ref)->with('sandbox_checked', true);
    }

    public function callback(TripaySandboxCallbackRequest $request): array
    {
        $this->sandbox->apply($request->validated());

        return ['success' => true];
    }
}
