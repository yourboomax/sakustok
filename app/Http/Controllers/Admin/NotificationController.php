<?php

namespace App\Http\Controllers\Admin;

use App\Services\AdminNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NotificationController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(AdminNotifications::feed($request->user()));
    }

    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['through' => ['required', 'integer', 'min:1']]);
        AdminNotifications::markRead($request->user(), (int) $data['through']);

        return $this->index($request);
    }

    public function email(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'groups' => ['sometimes', 'array', 'max:'.count(AdminNotifications::GROUPS)],
            'groups.*' => ['string', 'distinct', Rule::in(array_keys(AdminNotifications::GROUPS))],
        ]);
        AdminNotifications::configure($request->user(), $data['groups'] ?? []);

        return to_route('admin.team.index')->with('notice', 'Pilihan email Anda disimpan.');
    }
}
