<?php

namespace App\Http\Controllers;

use App\Services\ServiceReadiness;
use Illuminate\View\View;

class PublicStatusController extends Controller
{
    public function __invoke(ServiceReadiness $readiness): View
    {
        return view('status', $readiness->publicStatus());
    }
}
