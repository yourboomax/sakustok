<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompanyRequest;
use App\Services\CompanyService;
use App\Services\ServiceReadiness;
use App\Support\CategoryLabel;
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

    public function guide(string $page): View
    {
        return view('member.help', ['page' => $page, ...$this->data($page)]);
    }

    public function products(string $type): View
    {
        $data = $this->data('produk');

        return view('company', ['page' => 'produk', 'typeFilter' => $type, ...$data]);
    }

    public function contact(CompanyRequest $request): RedirectResponse
    {
        $this->company->contact($request->validated());

        return redirect()->route($request->routeIs('member.contact') ? 'member.guide' : 'company.page', 'kontak')
            ->with('contact_sent', 'Pesan Anda sudah diterima tim SakuStok.');
    }

    public function subscribe(CompanyRequest $request): RedirectResponse
    {
        $this->company->subscribe($request->validated('newsletter_email'));

        return redirect()->route('home')->with('subscribed', 'Email Anda sudah terdaftar.');
    }

    public function testimonial(CompanyRequest $request): RedirectResponse
    {
        $this->company->testimonial($request->user(), $request->validated());

        // Beranda hanya memuat ulasan yang sudah tayang, jadi konfirmasinya ditampilkan di halaman ulasan.
        return redirect()->route('company.page', 'testimoni')->with('testimonial_sent', 'Ulasan Anda sudah diterima dan menunggu peninjauan.');
    }

    private function data(string $page): array
    {
        $data = $this->company->publicData();
        if (in_array($page, ['home', 'tentang'], true)) {
            $data += $this->company->directory();
        }
        if (in_array($page, ['home', 'faq'], true)) {
            $data['faq'] = Faq::items(app(ServiceReadiness::class)->publicStatus()['services']);
        }
        if ($page === 'produk') {
            $data['catalog'] = $this->company->catalog();
            $data['types'] = array_intersect_key(CategoryLabel::TYPES, $data['catalog']);
        }

        return $data;
    }
}
