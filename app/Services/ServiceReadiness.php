<?php

namespace App\Services;

use App\Services\Deposits\BinancePay;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ServiceReadiness
{
    public const SCAN_MINUTES = 10;

    public static function lastScan(): ?Carbon
    {
        $raw = DB::table('settings')->where('key', 'monitor_last_scan')->value('value');
        if (! $raw) {
            return null;
        }
        try {
            $at = Carbon::createFromFormat(DATE_ATOM, $raw);

            return $at && $at->toIso8601String() === $raw && ! $at->isFuture() ? $at : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private const READY = 'Siap';

    private const BLOCKED = 'Terhambat';

    private const UNKNOWN = 'Belum terverifikasi';

    private function check(string $name, ?bool $ok, string $reason, string $action): array
    {
        $state = match ($ok) {
            true => self::READY,
            false => self::BLOCKED,
            null => self::UNKNOWN,
        };

        return compact('name', 'state', 'reason', 'action');
    }

    private function recent(string $name, mixed $time, int $minutes, string $action): array
    {
        if (! $time) {
            return $this->check($name, null, 'Belum ada bukti.', $action);
        }
        $at = is_int($time) ? Carbon::createFromTimestampUTC($time) : Carbon::parse($time);
        $label = $at->timezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB';
        $fresh = $at->between(now()->subMinutes($minutes), now());

        return $this->check($name, $fresh ?: null, ($fresh ? 'Terakhir ' : 'Usang atau waktu tidak valid · ').$label, $action);
    }

    public static function recordWorker(?string $connection, ?string $queue): void
    {
        if ($connection && $connection === config('queue.default')
            && in_array(config("queue.connections.$connection.driver"), ['database', 'redis', 'beanstalkd', 'sqs'], true)
            && in_array($queue, ['transactions', 'poller'], true)) {
            cache()->put('operations.handler.'.$queue, now()->timestamp, 86400);
        }
    }

    private function heartbeat(string $name, string $key, int $minutes, string $action): array
    {
        $timestamp = cache('operations.'.$key);

        return $this->recent($name, is_int($timestamp) && $timestamp > 0 && $timestamp <= now()->timestamp ? $timestamp : null,
            $minutes, $action);
    }

    private function queue(string $queue): array
    {
        $name = 'Antrean '.$queue;
        $action = 'Periksa worker dan log kegagalan sebelum mencoba ulang.';
        $connection = config('queue.default');
        $driver = config("queue.connections.$connection.driver");
        if (! in_array($driver, ['database', 'redis', 'beanstalkd', 'sqs'], true)) {
            return $this->check($name, false, 'Worker asinkron tidak digunakan.', $action);
        }
        if ($driver === 'database') {
            $database = config("queue.connections.$connection.connection") ?: DB::getDefaultConnection();
            if ($database !== DB::getDefaultConnection() || config("queue.connections.$connection.table") !== 'jobs') {
                return $this->check($name, null, 'Sumber antrean berbeda dari tabel yang dipantau.', $action);
            }
            if (DB::table('jobs')->where('queue', $queue)
                ->where('available_at', '<', now()->subMinutes(10)->timestamp)->exists()) {
                return $this->check($name, false, 'Pekerjaan tertahan lebih dari 10 menit.', $action);
            }
        }
        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)
            || config('queue.failed.database') !== DB::getDefaultConnection() || config('queue.failed.table') !== 'failed_jobs') {
            return $this->check($name, null, 'Pencatatan kegagalan tidak dapat diverifikasi.', $action);
        }
        if (DB::table('failed_jobs')->where('queue', $queue)->where('failed_at', '>=', now()->subDay())->exists()) {
            return $this->check($name, false, 'Ada pekerjaan gagal dalam 24 jam.', $action);
        }

        return $this->heartbeat($name, 'handler.'.$queue, 30, $action);
    }

    private function reconciliation(): array
    {
        $day = now('Asia/Jakarta')->subMinutes(30)->subDay()->toDateString();
        $row = DB::table('reconciliations')->where('day', $day)->first();
        $name = 'Rekonsiliasi '.$day;
        $action = 'Bandingkan laporan pemasok dengan transaksi dan mutasi di Rekonsiliasi.';
        if (! $row) {
            return $this->check($name, null, 'Laporan harian belum ada atau usang.', $action);
        }
        if ($row->wallet_mismatches || $row->unresolved || ($row->reported !== null && $row->expected != $row->reported)) {
            return $this->check($name, false, "Selisih saldo: $row->wallet_mismatches · tertunda: $row->unresolved"
                .($row->reported !== null && $row->expected != $row->reported ? ' · nominal pemasok berbeda' : ''), $action);
        }

        return $this->check($name, $row->reported !== null ?: null, $row->reported === null ? 'Nominal pemasok belum dicatat.' : 'Laporan cocok.', $action);
    }

    /** Omnisaku menalangi modal tanpa deposit SakuStok, jadi hanya Digiflazz yang saldonya diperiksa. */
    private function supplierBalance(): array
    {
        $name = 'Saldo Digiflazz';
        $action = 'Periksa catatan saldo pemasok di beranda admin.';
        $snapshot = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value') ?? 'null', true);
        if (($snapshot['environment'] ?? null) !== 'live' || ! is_int($snapshot['amount'] ?? null)
            || ! is_string($snapshot['as_of'] ?? null) || ! Carbon::canBeCreatedFromFormat($snapshot['as_of'], 'd/m/Y H:i')) {
            return $this->check($name, null, 'Belum ada catatan produksi yang valid.', $action);
        }
        $time = Carbon::createFromFormat('!d/m/Y H:i', $snapshot['as_of'], 'Asia/Jakarta');
        $check = $this->recent($name, $time, 60, $action);
        if ($check['state'] === self::READY && $snapshot['amount'] <= 0) {
            return $this->check($name, false, 'Saldo pemasok kosong.', $action);
        }

        return $check;
    }

    private function catalog(): array
    {
        $sync = DB::table('catalog_syncs')->where('source', SupplierRegistry::primary())->where('environment', 'live')->latest('id')->first();
        $action = 'Periksa log sinkronisasi dan jadwalnya.';
        $catalog = $sync && $sync->status !== 'success'
            ? $this->check('Katalog', $sync->status === 'failed' ? false : null, $sync->status === 'failed' ? 'Sinkronisasi gagal.' : 'Sinkronisasi belum selesai.', $action)
            : $this->recent('Katalog', $sync?->updated_at, SupplierRegistry::primary() === SupplierRegistry::OMNISAKU ? SupplierRegistry::FRESH_MINUTES : 65, $action);
        $mapped = $this->hasSellableProduct();

        return [$catalog, $this->check('Pemetaan', $mapped, $mapped ? 'Ada SKU aktif yang memenuhi margin.' : 'Tidak ada SKU layak jual.',
            'Periksa pemetaan, status penjual dan margin minimum.')];
    }

    private function hasSellableProduct(): bool
    {
        return DB::table('products as p')->whereNull('p.deleted_at')->join('product_prices as pp', 'pp.product_id', '=', 'p.id')
            ->join('supplier_products as s', 's.product_id', '=', 'p.id')
            ->where('p.environment', 'live')->where('p.status', 'active')->where('pp.tier', 'public')
            ->where('s.supplier', SupplierRegistry::primary())->where('s.is_active', true)->where('s.is_blocked', false)
            ->where('s.cost', '>', 0)->whereRaw(H2hPricing::coveredSql())->exists();
    }

    /** Konfigurasi dan izin pesanan pemasok utama. */
    private function supplier(bool $live): array
    {
        $name = 'Pengaman '.SupplierRegistry::LABELS[SupplierRegistry::primary()];
        if (SupplierRegistry::primary() === SupplierRegistry::OMNISAKU) {
            return $this->check($name, $live, OmnisakuDriver::issue() ?? 'Jalur pesanan terbuka.', 'Periksa OMNISAKU_ORDERS_ENABLED di server dan menu API Privat SakuStok di Omnisaku.');
        }

        return $this->check($name, $live, match (true) {
            TradingMode::current() !== 'live' => 'Mode produksi tidak aktif.',
            blank(config('h2h.username')) => 'Identitas pemasok belum diatur.',
            blank(config('h2h.key')) => 'Kunci API belum diatur.',
            ! $live => 'Kunci callback belum diatur.',
            default => 'Parameter produksi lengkap.',
        }, 'Verifikasi mode dan konfigurasi di server.');
    }

    private function group(array $checks): array
    {
        $states = array_column($checks, 'state');
        $state = in_array(self::BLOCKED, $states, true) ? self::BLOCKED
            : (in_array(self::UNKNOWN, $states, true) ? self::UNKNOWN : self::READY);

        return compact('state', 'checks');
    }

    public function report(): array
    {
        $mode = DB::table('settings')->where('key', 'trading_mode')->value('value');
        $live = TradingMode::current() === 'live' && TradingMode::ordersEnabled();
        $wallet = DB::table('fraud_alerts')->whereIn('rule', ['wallet', 'refund'])->whereIn('state', ['open', 'investigating'])->exists();
        $common = [
            $this->recent('Pemeriksaan mutasi', self::lastScan(), self::SCAN_MINUTES, 'Periksa jadwal h2h:monitor dan hasil pemindaian.'),
            $this->check('Saldo dan refund', ! $wallet, $wallet ? 'Ada indikasi selisih yang belum ditutup.' : 'Tidak ada peringatan terbuka.', 'Periksa bukti di Anti-fraud dan mutasi terkait.'),
            $this->check('Mode basis data', $mode === null ? null : $mode === 'live', match ($mode) {
                null => 'Mode belum tercatat.', 'live' => 'Basis data produksi.', default => 'Basis data bukan untuk transaksi nyata.',
            }, 'Konfirmasi basis data yang dipakai. Jangan ubah penanda mode.'),
            $this->reconciliation(),
        ];
        $orders = DB::table('transactions')->where('mode', 'production')->where('environment', 'live');
        $stale = SupplierRegistry::exceptAwaiting(SupplierRegistry::overdue(clone $orders))->exists();
        $conflict = SupplierRegistry::exceptAwaiting((clone $orders)->where('needs_review', true))->exists();
        $deposits = DB::table('deposits')->where('environment', 'live')->where('method', '!=', BinancePay::METHOD);
        $review = (clone $deposits)->where('needs_review', true)->exists();
        $expired = (clone $deposits)->where('status', 'unpaid')->where('expired_at', '<=', now())->exists();
        $gatewayIssue = TradingMode::current() === 'live' ? TradingMode::depositOpeningIssue() : 'Mode produksi tidak aktif.';

        return [
            'Pembelian' => $this->group([
                ...$common,
                $this->supplier($live),
                $this->recent(SupplierRegistry::LABELS[SupplierRegistry::primary()].' · sukses produksi', $orders->where('status', 'success')->max('finalized_at'), 1440, 'Periksa riwayat penyelesaian pemasok.'),
                ...(SupplierRegistry::primary() === SupplierRegistry::OMNISAKU ? [] : [$this->supplierBalance()]),
                ...$this->catalog(),
                $this->queue('transactions'), $this->queue('poller'),
                $this->heartbeat('Jadwal pemeriksaan status', 'poll', 10, 'Periksa cron dan tugas h2h:poll.'),
                $this->check('Tinjauan pesanan', ! $conflict, $conflict ? 'Ada pesanan perlu ditinjau.' : 'Tidak ada pesanan ditandai.', 'Periksa konflik status pemasok.'),
                $this->check('Status pesanan', ! $stale, $stale ? 'Ada pesanan tertunda lebih dari 15 menit.' : 'Tidak ada pesanan lama tertunda.', 'Telusuri referensi awal tanpa mengirim pesanan baru.'),
            ]),
            'Deposit' => $this->group([
                ...$common,
                $this->check('Pengaman TriPay', $gatewayIssue === null, $gatewayIssue ?? 'Parameter produksi lengkap.',
                    'Periksa mode, kunci pembayaran, aktivasi dan metode deposit.'),
                $this->recent('TriPay · pembayaran terverifikasi', $deposits->where('status', 'paid')->where('needs_review', false)->max('paid_at'), 1440, 'Periksa callback pembayaran dan riwayat deposit.'),
                $this->heartbeat('Jadwal kedaluwarsa', 'expire', 10, 'Periksa cron dan tugas h2h:expire.'),
                $this->check('Status tagihan', ! $review && ! $expired, match (true) {
                    $review && $expired => 'Ada deposit perlu ditinjau dan tagihan melewati tenggat.',
                    $review => 'Ada deposit perlu ditinjau.',
                    $expired => 'Ada tagihan melewati tenggat.',
                    default => 'Tidak ada pengecualian.',
                }, 'Cocokkan tagihan dengan laporan gateway tanpa mengkredit ulang.'),
            ]),
        ];
    }

    /** Cache hanya dua status publik. Alasan, bukti dan tindakan tetap di panel admin. */
    public function publicStatus(): array
    {
        try {
            $live = TradingMode::current() === 'live';
        } catch (H2hException) {
            // Jangan teruskan pesan konfigurasi atau arahkan pengunjung kembali ke halaman ini.
            $live = false;
        }
        $orders = $live && TradingMode::ordersEnabled();
        $deposits = $live && TradingMode::depositsEnabled();
        // Jeda SKU terakhir dan perubahan mode tidak boleh mewarisi hasil siap selama TTL.
        $mode = $live ? DB::table('settings')->where('key', 'trading_mode')->value('value') : null;
        $modeState = match ($mode) {
            null => 'unset',
            'live' => 'live',
            default => 'other',
        };
        $mapped = $orders && $this->hasSellableProduct();
        $key = 'status.public.v2.'.(int) $orders.'.'.(int) $deposits.'.'.$modeState.'.'.(int) $mapped;

        return cache()->remember($key, 30, function () use ($orders, $deposits) {
            $report = $orders || $deposits ? $this->report() : [];
            $services = [];
            foreach (['Pembelian' => $orders, 'Deposit' => $deposits] as $name => $enabled) {
                $services[$name] = ! $enabled ? 'Belum tersedia' : match ($report[$name]['state'] ?? null) {
                    self::READY => self::READY,
                    self::BLOCKED => self::BLOCKED,
                    default => self::UNKNOWN,
                };
            }

            return ['services' => $services, 'asOf' => now('Asia/Jakarta')->format('d/m/Y H:i:s')];
        });
    }

    public function message(string $service): string
    {
        $enabled = $service === 'Deposit' ? TradingMode::depositsEnabled() : TradingMode::ordersEnabled();
        if (! $enabled || TradingMode::current() !== 'live') {
            return $service.' belum tersedia.';
        }

        $attributes = request()->attributes;
        if (! $attributes->has(self::class)) {
            $attributes->set(self::class, $this->report());
        }

        return self::describe($service, $attributes->get(self::class)[$service]['state']);
    }

    public static function describe(string $service, string $state): string
    {
        return match ($state) {
            'Belum tersedia' => $service.' belum tersedia.',
            self::READY => $service.' siap.',
            self::BLOCKED => $service.' sedang terhambat. Coba lagi nanti.',
            default => 'Kesiapan '.strtolower($service).' belum terverifikasi. Periksa riwayat sebelum mencoba lagi.',
        };
    }
}
