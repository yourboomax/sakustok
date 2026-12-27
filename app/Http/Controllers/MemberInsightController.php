<?php

namespace App\Http\Controllers;

use App\Services\MemberInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MemberInsightController
{
    public function __construct(private MemberInsights $insights) {}

    private function page(string $name, array $data): Response
    {
        return response()->view('member.'.$name, $data)->header('Cache-Control', 'private, no-store');
    }

    public function ranking(Request $request, string $group): Response
    {
        return $this->page('ranking', $this->insights->ranking($request->user(), $group));
    }

    public function updates(string $group): Response
    {
        return $this->page('updates', $this->insights->updates($group));
    }

    public function monitoring(Request $request, string $group): Response
    {
        return $this->page('monitoring', $this->insights->monitoring($request->user(), $group));
    }

    public function notifications(Request $request): JsonResponse
    {
        return response()->json(['items' => $this->insights->notifications($request->user())])
            ->header('Cache-Control', 'no-store, private');
    }

    public function announcements(): Response
    {
        return $this->page('information', ['items' => $this->insights->announcements()]);
    }

    public function sessions(Request $request): Response
    {
        return $this->page('sessions', $this->insights->sessions(
            $request->user(), $request->session()->getId(), $request->userAgent(), $request->ip(),
        ));
    }

    public function activity(Request $request): Response
    {
        return $this->page('activity', ['items' => $this->insights->activity($request->user())]);
    }
}
