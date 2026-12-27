<?php

use App\Models\Transaction;
use App\Services\AdminAudit;
use App\Services\AdminEntry;
use App\Services\AdminOperations;
use App\Services\AdminReconciliationService;
use App\Services\CatalogSyncService;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\BinanceRate;
use App\Services\Deposits\DepositService;
use App\Services\FraudMonitor;
use App\Services\H2hException;
use App\Services\ImportAllCatalogOffers;
use App\Services\LogRetention;
use App\Services\SellerScoring;
use App\Services\SupplierArchive;
use App\Services\Suppliers\OmnisakuCheck;
use App\Services\Suppliers\PartnerNotifications;
use App\Services\Suppliers\SharedCatalog;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TransactionProcessor;
use App\Services\WalletService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;

Artisan::command('admin:alamat', function () {
    $this->line(url(AdminEntry::segment()));
})->purpose('Tampilkan alamat masuk di terminal privat');

Artisan::command('h2h:sync {--source= : digiflazz, vip atau omnisaku. Kosong memakai sumber utama}', function (CatalogSyncService $sync) {
    try {
        $source = $this->option('source') ?: CatalogSyncService::source();
        $this->info('Sumber katalog prabayar: '.$source);
        $stats = app(PartnerNotifications::class)->sync($sync, $source);
        $this->info("Diterima: {$stats['received']}; terpetakan: {$stats['mapped']}; harga berubah: {$stats['repriced']}; SKU tidak tersedia: {$stats['unavailable']}; produk baru: {$stats['created']}.");

        return 0;
    } catch (H2hException $error) {
        $this->error($error->getMessage());

        return 1;
    }
})->purpose('Tarik katalog prabayar dan perbarui harga SKU terkurasi');

Artisan::command('h2h:archive-supplier {supplier : Pemasok yang tidak lagi dipakai} {--restore : Kembalikan arsip terakhir} {--force : Jalankan, bukan hanya menghitung}', function (SupplierArchive $archive) {
    try {
        $count = $archive->run($this->argument('supplier'), (bool) $this->option('restore'), (bool) $this->option('force'));
    } catch (H2hException $error) {
        $this->error($error->getMessage());

        return 1;
    }
    $this->info($count.' SKU '.($this->option('restore') ? 'dikembalikan' : 'diarsipkan').($this->option('force') ? '.' : ' bila dijalankan dengan --force.'));

    return 0;
})->purpose('Arsipkan SKU yang hanya dilayani pemasok lama tanpa menghapus riwayat pesanan');

Artisan::command('h2h:omnisaku-check', function (OmnisakuCheck $check) {
    try {
        $results = $check->run();
    } catch (H2hException $error) {
        $this->error($error->getMessage());

        return 1;
    }
    $this->table(['Pemeriksaan', 'Hasil'], array_map(fn ($name, $passed) => [$name, $passed ? 'Lolos' : 'Tidak sesuai'], array_keys($results), $results));

    return in_array(false, $results, true) ? 1 : 0;
})->purpose('Periksa jalur Omnisaku dengan kunci Development, tanpa transaksi atau saldo SakuStok');

Artisan::command('h2h:import-all {--margin= : Margin rupiah per produk}', function (ImportAllCatalogOffers $importer, AdminOperations $operations) {
    $margin = $this->input->hasParameterOption('--margin')
        ? $importer->parseMargin($this->option('margin'))
        : $operations->settings()['default_margin'];
    if ($margin === null) {
        $this->error(ImportAllCatalogOffers::INVALID_MARGIN);

        return 1;
    }
    $result = $importer->import(null, $margin);
    $this->info("{$result['created']} produk diimpor, {$result['skipped']} kode dilewati. {$result['pending_curation']} menunggu kurasi.");
})->purpose('Impor penawaran sumber utama yang tersedia dan tahan kategori tak dikenal untuk kurasi');

Artisan::command('h2h:settle-stopped {trx_id} {token} {--sender-stopped} {--actor= : ID admin aktif yang bertanggung jawab} {--reason= : Alasan, 5 sampai 200 karakter} {--release-lease : Lepas izin worker mati tanpa menyelesaikan pesanan}', function (TransactionProcessor $processor) {
    $actor = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! $this->option('sender-stopped') || ! $actor) {
        $id = Transaction::where('trx_id', $this->argument('trx_id'))->value('id');
        AdminAudit::cli('h2h:settle-stopped', 'transaction.recovery_denied', 'transaction', $id ?? 0, null, 'denied',
            ! $actor ? 'missing_actor' : 'missing_attestation', ['claimed_actor' => $actor ?: null]);
        $this->error('Isi --actor dan pastikan pengirim telah berhenti sebelum memakai --sender-stopped.');

        return 1;
    }
    try {
        $settled = $processor->settleStoppedSend($this->argument('trx_id'), $this->argument('token'), $actor, (string) $this->option('reason'),
            (string) $this->secret('Kode autentikator admin', false), (bool) $this->option('release-lease'));
    } catch (H2hException $error) {
        AdminAudit::cli('h2h:settle-stopped', 'transaction.recovery_denied', 'transaction', 0, null, 'denied', $error->reason, ['claimed_actor' => $actor]);
        $settled = false;
    }
    if (! $settled) {
        $this->error('Periksa admin aktif, kode autentikator, alasan, penghentian worker, token, tenggat dan bukti final. Pesanan tidak diubah.');

        return 1;
    }
    $this->info($this->option('release-lease') ? 'Izin worker dilepas. Pesanan tetap pending untuk pemeriksaan bukti.' : 'Bukti final diproses. Periksa hasil dan status tinjauan.');
})->purpose('Selesaikan satu pesanan setelah proses pengirim terbukti berhenti permanen');

Artisan::command('h2h:monitor', function (FraudMonitor $monitor) {
    $count = $monitor->scan();
    $this->info("Pemindaian selesai: $count sinyal terdeteksi.");
})->purpose('Periksa sinyal keamanan dan anomali saldo tanpa mengubah transaksi');

Artisan::command('h2h:score-sellers', function (SellerScoring $scoring) {
    $count = $scoring->scoreAll();
    $this->info("Skor diperbarui untuk $count seller.");
})->purpose('Hitung skor seller dari riwayat upaya transaksi nyata tanpa mengubah urutan');

Artisan::command('h2h:prune-logs
    {--dry-run : Hitung tanpa menghapus}
    {--api-logs= : Hari retensi log API}
    {--security-events= : Hari retensi peristiwa keamanan}
    {--catalog-syncs= : Hari retensi sinkronisasi katalog}
    {--catalog-changes= : Hari retensi perubahan harga dan status produk}
    {--webhook-deliveries= : Hari sejak webhook terkirim}
    {--failed-jobs= : Hari sejak pekerjaan gagal}', function (LogRetention $retention) {
    $overrides = [];
    foreach (array_keys(LogRetention::DEFAULTS) as $table) {
        $option = str_replace('_', '-', $table);
        if ($this->input->hasParameterOption('--'.$option)) {
            $overrides[$table] = $this->option($option);
        }
    }
    $dryRun = $this->option('dry-run');
    try {
        $results = $retention->prune($overrides, $dryRun);
    } catch (ValidationException $error) {
        $this->error('Retensi harus berupa bilangan bulat 7–365000 hari. '.implode(' ', $error->validator->errors()->all()));

        return 1;
    }
    $this->table(['Tabel', 'Hari', $dryRun ? 'Akan dihapus' : 'Dihapus'], $results);

    return 0;
})->purpose('Pangkas log operasional sesuai retensi atau batas sementara per tabel');

Schedule::command('h2h:monitor')->everyMinute()->withoutOverlapping(5);

// Cron hosting berjalan tiap 5 atau 6 menit, jadi jadwal harus jatuh di menit kelipatan 30
// (00:20 tidak pernah terpanggil oleh cron */6).
Schedule::command('h2h:prune-logs')->timezone('Asia/Jakarta')->dailyAt('02:30')->withoutOverlapping();

Schedule::call(fn () => app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->subDay()->toDateString()))
    ->name('h2h:reconcile')->timezone('Asia/Jakarta')->dailyAt('00:30')->withoutOverlapping();

Schedule::call(fn () => app(TransactionProcessor::class)->poll())->name('h2h:poll')->everyMinute()->withoutOverlapping(5)
    ->onSuccess(fn () => cache()->put('operations.poll', now()->timestamp, 86400));
Schedule::call(fn () => app(DepositService::class)->expire())->name('h2h:expire')->everyMinute()->withoutOverlapping(5)
    ->onSuccess(fn () => cache()->put('operations.expire', now()->timestamp, 86400));
Schedule::call(fn () => app(WalletService::class)->expireVouchers())
    ->name('h2h:expire-vouchers')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(BinanceRate::class)->refresh())->name('h2h:binance-rate')->everyMinute()
    ->when(fn () => BinancePay::accepting())->withoutOverlapping(2);
Schedule::command('h2h:sync')->cron(SharedCatalog::enabled() ? '* * * * *' : '*/30 * * * *')->withoutOverlapping(10)
    ->when(fn () => CatalogSyncService::source() === 'digiflazz' && CatalogSyncService::ready()
        && SharedCatalog::syncDue());
// Menit kelipatan 30 dan 15 tetap terpanggil oleh cron hosting tiap 5 atau 6 menit.
Schedule::command('h2h:sync --source=vip')->cron('*/30 * * * *')->withoutOverlapping(10)
    ->when(fn () => SupplierRegistry::enabled(SupplierRegistry::VIP) && in_array(SupplierRegistry::VIP, CatalogSyncService::sources(), true));
Schedule::call(fn () => app(PartnerNotifications::class)->process(app(TransactionProcessor::class)))
    ->name('h2h:partner-updates')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(PartnerNotifications::class)->prune())
    ->name('h2h:prune-partner-updates')->dailyAt('03:00')->withoutOverlapping(10);
Schedule::command('h2h:sync --source=omnisaku')->everyMinute()->withoutOverlapping(10)
    ->when(fn () => SupplierRegistry::enabled(SupplierRegistry::OMNISAKU)
        && (CatalogSyncService::due(SupplierRegistry::OMNISAKU, 10) || app(PartnerNotifications::class)->catalogDue()));
Schedule::command('h2h:score-sellers')->hourly()->withoutOverlapping(10);
Schedule::command('tripay:reconcile')->everyMinute()->when(fn () => config('h2h.tripay.reconcile') === true)
    ->withoutOverlapping(5)->runInBackground();
Schedule::command('h2h:telegram')->everyMinute()->withoutOverlapping(5)->runInBackground()
    ->when(fn () => config('telegram_ops.enabled') === true);
