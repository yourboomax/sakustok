<?php

namespace App\Http\Controllers;

use App\Actions\OperationsMonitor;
use App\Http\Requests\Admin\FraudReviewRequest;
use App\Http\Requests\Admin\MonitoringRequest;
use App\Services\FraudMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MonitoringController
{
    public function __construct(private OperationsMonitor $monitor) {}

    public function index(): View
    {
        return view('admin.monitoring', $this->monitor->summary());
    }

    public function logs(MonitoringRequest $request): View
    {
        return view('admin.logs', $this->monitor->logs($request->validated()));
    }

    public function alerts(MonitoringRequest $request): View
    {
        return view('admin.alerts', $this->monitor->alerts($request->validated()));
    }

    public function alert(int $alert): View
    {
        return view('admin.alert', $this->monitor->alert($alert));
    }

    public function scan(Request $request, FraudMonitor $fraud): RedirectResponse
    {
        $count = $fraud->scan($request->user());

        return back()->with('notice', "Pemindaian selesai. Ada $count sinyal yang memenuhi aturan saat ini.");
    }

    public function review(FraudReviewRequest $request, int $alert, FraudMonitor $fraud): RedirectResponse
    {
        $fraud->review($request->user(), $alert, $request->validated());

        return back()->with('notice', 'Catatan dan status pemeriksaan tersimpan di log audit.');
    }
}
