<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Services\TradingMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TripayDetail
{
    public function __construct(private TripayDriver $tripay) {}

    public function enabled(): bool
    {
        if (config('h2h.tripay.reconcile') !== true || config('h2h.driver') !== 'digiflazz'
            || TradingMode::current() !== 'live') {
            return false;
        }

        // Jeda hanya menutup penerbitan. Jangan inisialisasi mode DB dari pemeriksaan detail.
        return $this->tripay->configured()
            && DB::table('settings')->where('key', 'trading_mode')->value('value') === 'live';
    }

    /** Return normalized callback evidence or a safe diagnostic code. */
    public function read(Deposit $deposit): array|string
    {
        if (! $this->enabled() || $deposit->environment !== 'live' || ! filled($deposit->gateway_ref)) {
            return 'configuration';
        }
        if (! $this->tripay->matchesInvoice($deposit)) {
            return 'invoice';
        }
        try {
            $response = Http::withoutRedirecting()->withToken(config('h2h.tripay.key'))
                ->acceptJson()->connectTimeout(2)->timeout(5)
                ->get('https://tripay.co.id/api/transaction/detail', ['reference' => $deposit->gateway_ref]);
        } catch (ConnectionException) {
            return 'network';
        }
        if ($response->serverError() || $response->status() === 429) {
            return 'unavailable';
        }
        $d = $response->json('data');
        if (! $response->ok() || $response->json('success') !== true || ! is_array($d)
            || ! in_array($d['status'] ?? null, ['UNPAID', 'PAID', 'EXPIRED', 'FAILED'], true)) {
            return 'invalid_response';
        }
        if (($d['reference'] ?? null) !== $deposit->gateway_ref
            || ($d['merchant_ref'] ?? null) !== $deposit->merchant_ref
            || ($d['payment_method'] ?? null) !== $deposit->method
            || ($d['expired_time'] ?? null) !== $deposit->expired_at->timestamp
            || ! filled($d['customer_email'] ?? null) || ! is_string($d['customer_email'])) {
            return 'identity';
        }
        if ($deposit->amount <= 0 || $deposit->fee < 0 || $deposit->fee > PHP_INT_MAX - $deposit->amount
            || ($d['amount'] ?? null) !== $deposit->amount + $deposit->fee
            || ($d['fee_customer'] ?? null) !== $deposit->fee || ($d['fee_merchant'] ?? null) !== 0
            || ($d['total_fee'] ?? null) !== $deposit->fee || ($d['amount_received'] ?? null) !== $deposit->amount) {
            return 'amount';
        }
        $paid = $d['paid_at'] ?? null;
        if ($d['status'] === 'PAID') {
            if (is_string($paid) && preg_match('/^[1-9][0-9]{0,10}$/D', $paid)) {
                $paid = (int) $paid;
            }
            if (! is_int($paid) || $paid < $deposit->created_at->timestamp || $paid > now()->timestamp) {
                return 'payment_time';
            }
        } elseif ($paid !== null) {
            return 'payment_time';
        }

        return [
            'reference' => $d['reference'], 'merchant_ref' => $d['merchant_ref'],
            'payment_method_code' => $d['payment_method'], 'total_amount' => $d['amount'],
            'fee_customer' => $d['fee_customer'], 'amount_received' => $d['amount_received'],
            'fee_merchant' => $d['fee_merchant'], 'total_fee' => $d['total_fee'],
            'status' => $d['status'], 'paid_at' => $paid, 'customer_email' => $d['customer_email'],
        ];
    }
}
