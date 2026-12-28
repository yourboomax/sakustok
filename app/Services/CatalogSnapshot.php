<?php

namespace App\Services;

use Countable;
use Generator;
use RuntimeException;
use SplTempFileObject;

/**
 * Salinan katalog yang terlalu besar untuk memori server. Hanya daftar kodenya yang tinggal di memori.
 * Berkas sementaranya privat dan hilang ketika proses selesai.
 */
final class CatalogSnapshot implements Countable
{
    private SplTempFileObject $file;

    /** @var array<string, int> */
    private array $codes = [];

    public function __construct()
    {
        $this->file = new SplTempFileObject(1_048_576);
    }

    /** False bila kodenya sudah ada, karena satu kode tidak boleh berisi dua paket. */
    public function append(array $offer): bool
    {
        $code = mb_strtolower($offer['buyer_sku_code']);
        if (isset($this->codes[$code])) {
            return false;
        }
        if ($this->file->fseek(0, SEEK_END) !== 0 || ($offset = $this->file->ftell()) === false) {
            throw new RuntimeException('Penyimpanan sementara katalog tidak dapat dibaca.');
        }
        $line = json_encode($offer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        if ($this->file->fwrite($line) !== strlen($line)) {
            throw new RuntimeException('Penyimpanan sementara katalog gagal.');
        }
        $this->codes[$code] = $offset;

        return true;
    }

    public function get(string $code): ?array
    {
        $offset = $this->codes[mb_strtolower($code)] ?? null;
        if ($offset === null) {
            return null;
        }
        if ($this->file->fseek($offset) !== 0) {
            throw new RuntimeException('Indeks katalog tidak terbaca.');
        }
        $record = json_decode($this->file->fgets(), true, flags: JSON_THROW_ON_ERROR);

        return $record['buyer_sku_code'] === $code ? $record : null;
    }

    public function count(): int
    {
        return count($this->codes);
    }

    /** @return Generator<int, list<array>> */
    public function batches(int $size): Generator
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('Ukuran batch harus positif.');
        }
        $this->file->rewind();
        $batch = [];
        $total = count($this->codes);
        for ($read = 0; $read < $total; $read++) {
            $batch[] = json_decode($this->file->fgets(), true, 16, JSON_THROW_ON_ERROR);
            if (count($batch) === $size) {
                $next = $this->file->ftell();
                yield $batch;
                // Pembaca boleh mencari satu kode di antara dua batch atau mengulang setelah rollback.
                if ($next === false || $this->file->fseek($next) !== 0) {
                    throw new RuntimeException('Halaman katalog tidak terbaca.');
                }
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }
}
