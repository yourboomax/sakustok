<?php

namespace Tests\Unit;

use App\Support\GamePackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Pola nama diambil dari katalog, bukan dari satu gim saja. */
final class GamePackageTest extends TestCase
{
    public static function details(): array
    {
        return [
            ['Mobile Legends', '86 Diamonds (78 + 8 Bonus)', '86 Diamonds', 78, 8],
            ['Mobile Legends', '78 + 8 Diamonds', '86 Diamonds', 78, 8],
            ['Mobile Legends', 'Mobile Legends 14 Diamonds (13+1)', '14 Diamonds', 13, 1],
            ['Mobile Legends', '14 (14 + 0) Diamonds', '14 Diamonds', 14, 0],
            ['Mobile Legends', '100 + 10 Bonus', '110 Diamonds', 100, 10],
            ['Genshin Impact', '300 + 30 Genesis Crystals', '330 Genesis Crystals', 300, 30],
            ['Honkai Star Rail', '3880 (3280+600) Oneiric Shard', '3.880 Oneiric Shard', 3280, 600],
            ['Blood Strike', '100 + 5 Golds', '105 Golds', 100, 5],
            ['PUBG Mobile', '8.100 UC (6000 + 2100)', '8.100 UC', 6000, 2100],
            ['PUBG Mobile', '325 UC (300 + 25) Instant', '325 UC Instant', 300, 25],
            ['PUBG: New State Mobile', '1500 + 80 Bonus NC', '1.580 NC', 1500, 80],
            ['Delta Force', '19 (18 + 1) Delta Coins - Garena', '19 Delta Coins - Garena', 18, 1],
            ['The Moonlit Oath', '1.100 (1.000 Ingots +.100 Bonus)', '1.100 Ingots', 1000, 100],
            ['Eggy Party', '60 eggy coins + 3 Bonus', '63 Eggy Coins', 60, 3],
            ['Dynasty Heroes', '2999 Voucher +449 Voucher', '3.448 Voucher', 2999, 449],
            ['Identity V', '60 + 6 Extra Echoes', '66 Echoes', 60, 6],
            ['Banishers Faiths Entwined', 'Banishers: Faiths Entwined 6 + 1 Token', '7 Token', 6, 1],
            ['Ragnarok M Classic', '32.8 Million + 2.7 Million Zeny', '35.500.000 Zeny', 32_800_000, 2_700_000],
            ['Pixel Gun 3D', '60 + 6 Pixel Pass Tickets', '66 Pixel Pass Tickets', 60, 6],
        ];
    }

    #[DataProvider('details')]
    public function test_main_amount_and_bonus_are_read_for_every_game(string $brand, string $name, string $label, int $base, int $bonus): void
    {
        $package = GamePackage::read($name, $brand);
        $this->assertSame([$label, $base, $bonus, $base + $bonus], [$package->label, $package->base, $package->bonus, $package->total]);
        $this->assertSame($bonus === 0 ? 'Tanpa bonus' : GamePackage::format($base).' + '.GamePackage::format($bonus).' bonus', $package->summary());
        $this->assertSame(['Nominal utama', 'Bonus', 'Total'], array_keys($package->facts()));
        $this->assertSame([$base, $bonus, $base + $bonus, 'name'], [$package->nominal()['base'], $package->nominal()['bonus'], $package->nominal()['total'], $package->nominal()['source']]);
    }

    /** Total 300 belum tentu 330, dan jumlah yang tidak cocok bukan rincian. */
    #[TestWith(['Zenless Zone Zero', '300 Monochrome', 300])]
    #[TestWith(['Free Fire', '70 Diamond', 70])]
    #[TestWith(['PUBG Mobile', '100 UC (90 + 20)', null])]
    #[TestWith(['PUBG Mobile', '60 UC + 2 tiket', null])]
    #[TestWith(['Mobile Legends', '1.5 Diamonds', null])]
    #[TestWith(['Mobile Legends', '86 Diamonds + Starlight Member', null])]
    #[TestWith(['Mobile Legends', 'Weekly Diamond Pass 7x', null])]
    #[TestWith(['Rush Royale', 'Premium 10 days', null])]
    #[TestWith(['Growtopia', '1 Year Subscription Token', null])]
    #[TestWith(['Ghost Story', 'Love Destiny 65 Jade Giftpack', null])]
    #[TestWith(['Genshin Impact', 'Blessing of the Welkin Moon 2x', null])]
    public function test_a_missing_or_wrong_split_is_never_guessed(string $brand, string $name, ?int $total): void
    {
        $package = GamePackage::read($name, $brand);
        $this->assertSame([$total, null, null, null], [$package->total, $package->bonus, $package->summary(), $package->nominal()]);
        $this->assertArrayNotHasKey('Bonus', $package->facts());
    }

    public function test_conditions_multipliers_and_different_units_stay_as_written(): void
    {
        $first = GamePackage::read('50 + 200 Platinum First Purchase', 'Rainbow Six Mobile');
        $this->assertSame([true, '50 + 200 Platinum First Purchase', '50 + 200 bonus', null], [$first->first, $first->label, $first->summary(), $first->nominal()]);
        $promo = GamePackage::read('50 + 50 Bonus', 'Mobile Legends');
        $this->assertSame(['50 + 50 Bonus', '50 + 50 bonus'], [$promo->label, $promo->summary()]);

        $many = GamePackage::read('6480 + 1620 Delta Coins X2', 'Delta Force (Steam)');
        $this->assertSame([2, '2 paket × (6.480 + 1.620 bonus)', null], [$many->times, $many->summary(), $many->nominal()]);
        $this->assertSame(['8.100 Delta Coins per paket', '2'], [$many->facts()['Total'], $many->facts()['Jumlah paket']]);

        $mixed = GamePackage::read('300 Crystals + 30 Diamonds', 'Love and Deepspace');
        $this->assertSame([null, true, ['Isi paket' => '300 Crystals dan 30 Diamonds']], [$mixed->total, $mixed->currencies, $mixed->facts()]);
        $bundle = GamePackage::read('Mingguan + 20 Diamond', 'Free Fire');
        $this->assertSame([null, false, ['Isi paket' => 'Mingguan dan 20 Diamonds']], [$bundle->total, $bundle->currencies, $bundle->facts()]);

        $open = GamePackage::read('217 Ticket + Bonus', 'Moonlight Blade M');
        $this->assertSame([true, null, null], [$open->unstated, $open->summary(), $open->nominal()]);
        $this->assertSame('Ada. Jumlahnya tidak tercantum pada paket ini.', $open->facts()['Bonus']);
    }

    public function test_an_equivalent_package_only_fills_a_matching_total(): void
    {
        $nominal = ['base' => 6000, 'bonus' => 2100, 'unit' => 'UC', 'source' => 'equivalent'];
        $filled = GamePackage::read('8.100 UC', 'PUBG Mobile', $nominal);
        $this->assertSame(['8.100 UC', '6.000 + 2.100 bonus', 'equivalent'], [$filled->label, $filled->summary(), $filled->nominal()['source']]);
        $this->assertArrayHasKey('Dasar rincian', $filled->facts());
        // Nama yang kemudian dilengkapi pemasok tetap berasal dari paket setara.
        $this->assertTrue(GamePackage::read('8.100 UC (6.000 + 2.100 Bonus)', 'PUBG Mobile', $nominal)->equivalent);
        $this->assertFalse(GamePackage::read('8.100 UC', 'PUBG Mobile', ['source' => 'name'] + $nominal)->equivalent);

        foreach (['8.200 UC', '8.100 Gold', 'First Top Up 8.100 UC', '8.100 UC x 2', '8.100 UC + Bonus'] as $name) {
            $this->assertNull(GamePackage::read($name, 'PUBG Mobile', $nominal)->bonus, $name);
        }
        $own = GamePackage::read('14 Diamonds (13 + 1)', 'Mobile Legends', ['base' => 14, 'bonus' => 0, 'unit' => 'Diamonds', 'source' => 'equivalent']);
        $this->assertSame([13, 1, false], [$own->base, $own->bonus, $own->equivalent]);
        $this->assertSame('Tanpa bonus', GamePackage::read('14 Diamond', 'Mobile Legends', ['base' => 14, 'bonus' => 0, 'unit' => 'Diamonds', 'source' => 'equivalent'])->summary());
    }
}
