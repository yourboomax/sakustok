<?php

namespace App\Http\Controllers;

use App\Services\Games\MlbbRegion;
use App\Support\GameRegion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class GameCheckController extends Controller
{
    public function __construct(private MlbbRegion $region) {}

    public function show(Request $request): View
    {
        $result = $request->session()->get('mlbb.result');
        if (($result['owner'] ?? null) !== $request->user()->id || ($result['until'] ?? 0) <= now()->timestamp) {
            $result = null;
        }

        return view('member.region', [
            'available' => $this->region->available(), 'result' => $result['data'] ?? null,
            'brand' => $this->region->brand(), 'selection' => $result['selection'] ?? null,
        ]);
    }

    public function check(Request $request): RedirectResponse
    {
        $request->session()->forget('mlbb.result');
        $input = $request->validate([
            'action' => ['required', 'in:sample,check'],
            'player' => ['exclude_unless:action,check', 'required', 'string', 'regex:/\A[0-9]{5,12}\z/'],
            'zone' => ['exclude_unless:action,check', 'required', 'string', 'regex:/\A[0-9]{3,5}\z/'],
        ], ['player.*' => 'User ID harus berisi 5 sampai 12 angka.', 'zone.*' => 'Server ID harus berisi 3 sampai 5 angka.']);
        $data = $input['action'] === 'sample' ? $this->region->example()
            : $this->region->check($request->user(), $input['player'], $input['zone']);
        $request->session()->put('mlbb.result', [
            'owner' => $request->user()->id, 'selection' => Str::random(32),
            'until' => now()->addMinutes(2)->timestamp, 'data' => $data,
        ]);

        return to_route('tools.region');
    }

    public function select(Request $request): RedirectResponse
    {
        $result = $request->session()->get('mlbb.result');
        $brand = $this->region->brand();
        if (! $brand || ! $this->region->available() || ! $this->matches($request, $result)
            || $result['until'] <= now()->timestamp || $result['data']['simulated'] !== false) {
            return to_route('tools.region')->withErrors(['player' => 'Periksa lagi akun tujuan sebelum memilih produk.']);
        }

        $request->session()->forget('mlbb.result');

        $region = mb_strtolower((string) $result['data']['country_code']);
        $region = isset(GameRegion::LABELS[$region]) ? $region : GameRegion::UNKNOWN;

        // Nominal yang terbuka mengikuti wilayah akun yang baru diperiksa, bukan selalu Indonesia.
        return to_route('orders.create', ['layanan' => 'game', 'brand' => $brand, 'region' => $region, 'pilihan' => $result['selection']])
            ->with('mlbb_target', [
                'selection' => $result['selection'], 'owner' => $result['owner'], 'until' => $result['until'],
                'brand' => $brand, 'region' => $region, 'destination' => $result['data']['player'], 'zone' => $result['data']['zone'],
            ]);
    }

    public function clear(Request $request): RedirectResponse
    {
        if ($this->matches($request, $request->session()->get('mlbb.result'))) {
            $request->session()->forget('mlbb.result');
        }

        return to_route('tools.region');
    }

    private function matches(Request $request, ?array $result): bool
    {
        return ($result['owner'] ?? null) === $request->user()->id && isset($result['selection'])
            && $request->input('selection') === $result['selection'];
    }
}
