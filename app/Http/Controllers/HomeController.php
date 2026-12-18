<?php

namespace App\Http\Controllers;

use App\Services\TradingMode;
use Illuminate\View\View;

class HomeController
{
    public function __invoke(): View
    {
        return view('welcome', [
            'demo' => TradingMode::current() !== 'live',
            'services' => [
                'game' => ['Top up game', 'Mobile Legends, Free Fire', route('dashboard', ['layanan' => 'game'])],
                'pulsa' => ['Pulsa reguler', 'Pulsa prabayar', route('dashboard', ['layanan' => 'pulsa'])],
                'data' => ['Paket data', 'Paket internet', null],
                'listrik' => ['Token PLN', 'Listrik prabayar', null],
                'dompet' => ['Isi saldo', 'Deposit member', route('dashboard').'#deposit'],
                'voucher' => ['Voucher', 'Kode digital', null],
                'streaming' => ['Streaming', 'Paket hiburan', null],
                'api' => ['API H2H', 'Panduan integrasi', route('docs')],
            ],
        ]);
    }
}
