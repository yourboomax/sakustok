<?php

namespace App\Http\Controllers;

use App\Actions\MemberPanel;
use App\Http\Requests\Member\CatalogFilterRequest;
use App\Http\Requests\Member\FavoriteRequest;
use App\Http\Requests\Member\HistoryRequest;
use App\Http\Requests\OrderRequest;
use App\Services\CatalogService;
use App\Services\DigitalDelivery;
use App\Services\TransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MemberController
{
    public function __construct(private MemberPanel $panel) {}

    public function index(Request $request): View
    {
        return view('member.home', $this->panel->home($request->user()));
    }

    public function buy(CatalogFilterRequest $request): View
    {
        $data = $this->panel->buy($request->user(), $request->validated());
        $target = $request->session()->get('mlbb_target');
        // Hanya pengalihan dari hasil yang dipilih di tab ini yang boleh mengisi ID.
        if (($target['owner'] ?? null) === $request->user()->id && ($target['until'] ?? 0) > now()->timestamp
            && isset($target['selection']) && $target['selection'] === $request->query('pilihan')
            && $target['brand'] === ($data['initialBrand'] ?? null)) {
            $data['verifiedTarget'] = $target;
        }

        return view('member.buy', $data);
    }

    public function reorder(Request $request, int $order): Response
    {
        return response()->view('member.buy', $this->panel->reorder($request->user(), $order))
            ->header('Cache-Control', 'no-store, private');
    }

    public function favorite(FavoriteRequest $request, CatalogService $catalog): RedirectResponse
    {
        $data = $request->validated();
        $catalog->setFavorite($request->user()->id, $data['sku'], (bool) $data['save']);

        return back()->with('notice', $data['save'] ? 'Produk disimpan di favorit.' : 'Produk dihapus dari favorit.');
    }

    public function order(OrderRequest $request, TransactionService $transactions): RedirectResponse
    {
        $order = $transactions->create($request->user(), $request->validated(), 'production', 'panel');

        return redirect()->route('orders.history')->with('notice', 'Pesanan '.$order->ref_id.' tercatat. Status diperbarui otomatis di halaman ini.');
    }

    public function history(HistoryRequest $request): View
    {
        return view('member.history', [
            'orders' => $this->panel->history($request->user(), $request->validated()),
            'statuses' => MemberPanel::STATUSES,
        ]);
    }

    public function orderDetail(Request $request, int $order): View
    {
        $found = $this->panel->orderDetail($request->user(), $order);
        abort_if($found === null, 404);

        return view('member.order', ['order' => $found, 'digital' => DigitalDelivery::available($found),
            'preparing' => DigitalDelivery::preparing($found)]);
    }

    /** Dipakai polling JS halaman riwayat; dibatasi throttle di route dan hanya milik user. */
    public function orderStatus(Request $request): JsonResponse
    {
        $ids = array_slice(array_filter(explode(',', (string) $request->query('ids'))), 0, 20);

        return response()->json(['orders' => $this->panel->orderStatuses($request->user(), $ids)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(HistoryRequest $request): StreamedResponse
    {
        [$orders, $includeQuantity] = $this->panel->orderExport($request->user(), $request->validated());

        return response()->streamDownload(function () use ($orders, $includeQuantity) {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['tanggal', 'trx_id', 'ref_id', 'sku', 'produk', 'tujuan', 'zona', 'harga', 'status', 'sn',
                ...($includeQuantity ? ['jumlah', 'terkirim', 'dana_kembali'] : [])], ',', '"', '');
            foreach ($orders as $order) {
                $row = [$order->created_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'), $order->trx_id, $order->ref_id, $order->sku,
                    $order->product?->name, $order->destination, $order->zone, $order->price, MemberPanel::STATUSES[$order->status], $order->memberSn(),
                    ...($includeQuantity ? [$order->quantity, $order->delivered_quantity, $order->returnedPrice()] : [])];
                // Cegah spreadsheet menjalankan isi kolom sebagai formula.
                fputcsv($stream, array_map(fn ($field) => is_string($field) && preg_match('/^\s*[=+@-]/u', $field) ? "'".$field : $field, $row), ',', '"', '');
            }
            fclose($stream);
        }, 'riwayat-transaksi-sakustok.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function mutations(CatalogFilterRequest $request): View
    {
        return view('member.mutations', $this->panel->mutations($request->user(), $request->validated()));
    }

    public function prices(CatalogFilterRequest $request): View
    {
        return view('member.prices', $this->panel->prices($request->user(), $request->validated()));
    }

    public function report(CatalogFilterRequest $request): View
    {
        return view('member.report', $this->panel->report($request->user(), $request->validated('periode') ?? 'today', $request->validated('grup')));
    }
}
