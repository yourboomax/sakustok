<?php

namespace App\Jobs;

use App\Services\H2hException;
use App\Services\ServiceReadiness;
use App\Services\TransactionProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ProcessTransaction implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    // Lebih lama dari HTTP pemasok (3 + 12 detik) dan tunggu GET_LOCK (20 detik).
    public const LOCK_SECONDS = 90;

    // Setiap putaran memakai seller baru atau memfinalkan pesanan. Batas ini hanya pengaman.
    public const MAX_ROUNDS = 10;

    // Jeda rilis ulang job cek ulang referensi saat kunci pesanan sedang dipegang worker lain.
    public const CHECK_RELEASE_SECONDS = 5;

    public function __construct(public int $transactionId, public ?int $checkAttemptId = null) {}

    public static function lockKey(int $transactionId): string
    {
        return 'transaction-job:'.$transactionId;
    }

    /**
     * Kunci per pesanan hanya mencegah dua worker memproses pesanan yang sama bersamaan.
     * Pengiriman ganda tetap dicegah send_token di bawah kunci baris.
     *
     * Job biasa yang gagal mengambil kunci tidak dirilis ulang. Sebagai gantinya, pemegang kunci
     * memeriksa ulang pesanan sesudah melepas kunci. Perubahan yang memicu job tersebut sudah
     * dikomit sebelum job gagal mengambil kunci, sehingga pemeriksaan ulang pasti melihatnya.
     * Pola ini juga berlaku pada driver sync, tempat job failover berjalan di dalam job asal.
     *
     * Cek ulang referensi (checkAttemptId) tidak bisa diwakili pemegang kunci, karena pemegang
     * hanya meneruskan failover. Job cek dirilis ulang dengan jeda, dibatasi $tries, lalu gagal
     * terlihat di failed_jobs. Pada driver sync job gagal langsung dengan H2hException 29.
     * Tidak ada yang dibuang diam-diam.
     */
    public function handle(TransactionProcessor $processor): void
    {
        $checkAttemptId = $this->checkAttemptId;
        $ran = false;
        $more = false;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $lock = Cache::lock(self::lockKey($this->transactionId), self::LOCK_SECONDS);
            if (! $lock->get()) {
                // Pemegang kunci yang sekarang meneruskan failover. Jangan kirim job lanjutan tambahan.
                $more = false;
                if ($checkAttemptId !== null) {
                    // Driver sync tidak pernah menjalankan ulang job yang dirilis. Tolak dengan jelas
                    // agar pemanggil tahu cek belum berjalan. Pesanan tetap pending dan tidak berubah.
                    if (! $this->job || $this->job instanceof SyncJob) {
                        throw new H2hException('29', 'Pesanan sedang diproses. Cek ulang belum berjalan, coba lagi beberapa detik lagi.', 409);
                    }
                    $this->attempts() < $this->tries
                        ? $this->release(self::CHECK_RELEASE_SECONDS)
                        : $this->fail(new RuntimeException('Cek ulang pesanan '.$this->transactionId.' tidak mendapat kunci pesanan.'));
                }
                break;
            }
            try {
                $before = $processor->failoverReady($this->transactionId);
                $processor->process($this->transactionId, $checkAttemptId);
                $ran = true;
            } finally {
                $lock->release();
            }
            // Putaran lanjutan hanya meneruskan failover, bukan cek ulang referensi lama.
            $checkAttemptId = null;
            $after = $processor->failoverReady($this->transactionId);
            $more = $after !== null && $after !== $before;
            if (! $more) {
                break;
            }
        }

        // Batas putaran tercapai tetapi failover masih berlanjut. Lanjutkan di job baru agar
        // worker lain mendapat giliran. Status lanjutan tetap tersimpan di basis data (pesanan
        // pending, upaya terakhir gagal, tanpa send_token), sehingga poller menemukannya lagi
        // bila job lanjutan ini hilang.
        if ($more) {
            self::dispatch($this->transactionId)->onQueue('transactions');
        }

        if ($ran && $this->job && ! $this->job->isReleased() && ! $this->job->hasFailed()) {
            rescue(fn () => ServiceReadiness::recordWorker($this->job->getConnectionName(), $this->job->getQueue()));
        }
    }
}
