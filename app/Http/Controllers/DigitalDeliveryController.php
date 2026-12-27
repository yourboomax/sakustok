<?php

namespace App\Http\Controllers;

use App\Actions\MemberPanel;
use App\Services\DigitalDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DigitalDeliveryController
{
    /** POST, supaya data akun tidak terbuka oleh pratinjau tautan atau riwayat browser. */
    public function __invoke(Request $request, int $order, MemberPanel $panel, DigitalDelivery $delivery): Response
    {
        $found = $panel->orderDetail($request->user(), $order);
        abort_if($found === null, 404);

        return response()->view('member.delivery', [
            'order' => $found, 'accounts' => $delivery->open($request->user(), $found, 'panel'),
        ])->header('Cache-Control', 'no-store, private');
    }
}
