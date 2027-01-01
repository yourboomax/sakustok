<?php

namespace Tests\Unit;

use App\Services\CatalogSnapshot;
use PHPUnit\Framework\TestCase;

final class CatalogSnapshotTest extends TestCase
{
    public function test_disk_backed_rows_can_be_replayed_and_looked_up_between_batches(): void
    {
        $snapshot = new CatalogSnapshot;
        $row = fn ($code) => ['buyer_sku_code' => $code, 'name' => str_repeat("Baris pertama\n", 5000)];
        foreach (range(1, 40) as $i) {
            $this->assertTrue($snapshot->append($row("Kode-$i")));
        }
        $this->assertFalse($snapshot->append($row('kode-1')));
        $this->assertSame($row('Kode-2'), $snapshot->get('Kode-2'));
        $this->assertNull($snapshot->get('kode-2'));
        $this->assertTrue($snapshot->append($row('123')));
        $this->assertTrue($snapshot->append($row('0123')));
        foreach ([5, 8] as $size) {
            $codes = [];
            foreach ($snapshot->batches($size) as $batch) {
                array_push($codes, ...array_column($batch, 'buyer_sku_code'));
                $this->assertSame($row('Kode-1'), $snapshot->get('Kode-1'));
            }
            $this->assertSame([...array_map(fn ($i) => 'Kode-'.$i, range(1, 40)), '123', '0123'], $codes);
        }
        $this->assertCount(42, $snapshot);
    }
}
