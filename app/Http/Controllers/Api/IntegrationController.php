<?php

namespace App\Http\Controllers\Api;

use App\Services\SandboxPlayground;
use App\Services\WebhookMonitor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class IntegrationController
{
    public function playground(Request $request, SandboxPlayground $sandbox): Response
    {
        $callback = $request->routeIs('integration.callback');
        $actions = $callback ? array_intersect_key(SandboxPlayground::ACTIONS, array_flip(['success', 'failed'])) : SandboxPlayground::ACTIONS;
        $action = $callback ? 'success' : 'balance';
        $result = [];
        if ($request->isMethod('post')) {
            $input = $request->all();
            $validator = Validator::make($input, [
                'action' => ['required', 'string', Rule::in(array_keys($actions))],
                'ref' => ['required_if:action,status', 'nullable', 'string', 'regex:'.SandboxPlayground::REFERENCE],
            ]);
            if (array_diff_key($input, array_flip(['_token', 'action', 'ref'])) || $validator->fails()) {
                $result['error'] = 'Pilih permintaan yang tersedia dan gunakan referensi dari sesi ini. Parameter tambahan tidak diterima.';
            } else {
                $action = $input['action'];
                $result = $sandbox->run($request->session(), $request->user()->id, $action, $action === 'status' ? $input['ref'] : null);
            }
        } elseif ($request->query()) {
            $result['error'] = 'Gunakan formulir tanpa parameter URL.';
        }
        $refs = array_keys($request->session()->get('playground.'.$request->user()->id, []));

        return response()->view('api.playground', compact('actions', 'action', 'result', 'refs', 'callback'), isset($result['error']) ? 422 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function monitor(Request $request, WebhookMonitor $monitor): Response
    {
        $filters = Validator::make($request->query(), [
            'mode' => ['nullable', 'string', 'in:sandbox,production'],
            'hours' => ['nullable', 'string', 'in:24,168,720'],
            'result' => ['nullable', 'string', Rule::in(array_keys(WebhookMonitor::LABELS))],
            'ref' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9_-]{1,100}$/D'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]);
        if ($filters->fails()) {
            return response()->view('api.monitor', ['invalid' => true], 422)->header('Cache-Control', 'private, no-store');
        }

        return response()->view('api.monitor', $monitor->search($request->user()->id, $filters->validated()))
            ->header('Cache-Control', 'private, no-store');
    }
}
