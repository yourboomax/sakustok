<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompanyRequest;
use App\Services\CompanyService;
use App\Services\ServiceReadiness;
use App\Support\Faq;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class HomeController
{
    public function __construct(private CompanyService $company) {}

    public function __invoke(): View
    {
        return view('welcome', $this->data('home'));
    }

    public function page(string $page): View
    {
        return view('company', ['page' => $page, ...$this->data($page)]);
    }

    public function contact(CompanyRequest $request): RedirectResponse
    {
        $this->company->contact($request->validated());

        return redirect()->route('company.page', 'kontak')->with('contact_sent', 'Pesan Anda sudah masuk ke kotak pesan admin.');
    }

    public function subscribe(CompanyRequest $request): RedirectResponse
    {
        $this->company->subscribe($request->validated('newsletter_email'));

        return redirect()->to(route('home').'#newsletter')->with('subscribed', 'Terima kasih. Pendaftaran newsletter telah diterima.');
    }

    public function testimonial(CompanyRequest $request): RedirectResponse
    {
        $this->company->testimonial($request->user(), $request->validated());

        return redirect()->to(route('home').'#testimoni')->with('testimonial_sent', 'Ulasan Anda sudah diterima dan menunggu peninjauan.');
    }

    private function data(string $page): array
    {
        $data = $this->company->publicData();
        if ($page === 'home') {
            $data += $this->company->directory();
        }
        if (in_array($page, ['home', 'faq'], true)) {
            $data['availability'] = app(ServiceReadiness::class)->publicStatus()['services'];
            $data['faq'] = Faq::items($data['availability']);
        }
        if ($page !== 'produk') {
            return $data;
        }
        $catalog = $this->company->catalog();
        $services = [];
        foreach (['game' => 'Top up game', 'pulsa' => 'Pulsa reguler', 'data' => 'Paket data', 'listrik' => 'PPOB', 'voucher' => 'Voucher', 'streaming' => 'Streaming', 'social' => 'Sosial Media', 'catalog' => 'Produk digital'] as $icon => $title) {
            $key = match ($icon) {
                'listrik' => 'ppob', 'catalog' => 'digital', default => $icon,
            };
            $items = $catalog[$key] ?? collect();
            if ($items->isNotEmpty()) {
                $services[$icon] = [$title, $items->pluck('brand')->unique()->take(3)->implode(', '),
                    route('company.page', 'produk').'#'.$key];
            }
        }
        $services['dompet'] = ['Saldo reseller', 'Pencatatan saldo dan transaksi setelah layanan aktif', route('docs')];
        $services['api'] = ['API H2H', 'Panduan integrasi', route('docs')];

        return [...$data, 'catalog' => $catalog, 'services' => $services];
    }
}
