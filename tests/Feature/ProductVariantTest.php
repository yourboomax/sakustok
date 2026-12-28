<?php

namespace Tests\Feature;

use App\Support\ProductVariant;
use Tests\TestCase;

final class ProductVariantTest extends TestCase
{
    public function test_diamond_amounts_are_checked_and_conditional_offers_keep_their_terms(): void
    {
        $game = ['brand' => 'Mobile Legends', 'category' => 'game', 'needs_zone' => true, 'region' => 'id'];
        foreach (['86 Diamonds (78 + 8 Bonus)', '86 (78+8) Diamonds', '78 + 8 Diamonds', '86 Diamond (78 + 8)'] as $name) {
            $variant = ProductVariant::describe(['name' => $name] + $game);
            $this->assertSame('86 Diamonds', $variant['name']);
            $this->assertSame(['78 Diamonds', '8 Diamonds', '86 Diamonds'], [$variant['facts']['Nominal utama'], $variant['facts']['Bonus'], $variant['facts']['Total']]);
            $this->assertSame('78 + 8 bonus', $variant['summary']);
            $this->assertSame('User ID + Zone ID', $variant['facts']['Format tujuan']);
            $this->assertSame('Indonesia', $variant['facts']['Wilayah akun']);
        }
        $this->assertSame('Hanya total diamond yang tercantum.', ProductVariant::describe(['name' => '86 Diamonds'] + $game)['facts']['Rincian bonus']);
        foreach (['86 Diamonds', '86 Diamonds (78 + 10 Bonus)', '86 Diamonds + Starlight Member', 'Weekly Diamond Pass 3x', 'First Top Up 50 + Bonus Diamonds', '1.5 Diamonds'] as $name) {
            $variant = ProductVariant::describe(['name' => $name] + $game);
            $this->assertNull($variant['summary']);
            $this->assertStringNotContainsString('Diamonds', $variant['facts']['Bonus'] ?? '');
        }
        $name = '55 Diamonds (50 + 5 Bonus) 2x Bonus First Top Up';
        $variant = ProductVariant::describe(['name' => $name] + $game);
        $this->assertSame($name, $variant['name']);
        $this->assertStringContainsString('top up pertama', $variant['condition']);
        $this->assertSame('55 Diamonds', $variant['facts']['Total']);
    }

    public function test_details_follow_the_input_schema_and_units_of_each_variant(): void
    {
        $game = ['category' => 'game', 'brand' => 'PUBG Mobile'];
        foreach (['8.100 UC (6000 + 2100)' => '8.100 UC', '3280 + 600 Genesis Crystals' => '3.880 Genesis Crystals',
            '8250 (7500 Ingots + 750 Bonus)' => '8.250 Ingots', '150 (100 + 50) Gold' => '150 Gold', '10 Voucher + 5 Voucher' => '15 Voucher'] as $name => $total) {
            $this->assertSame($total, ProductVariant::describe(['name' => $name] + $game)['facts']['Total']);
        }
        foreach (['60 UC + 2 tiket', '100 UC (90 + 20)', '2x 50 + 50 Ticket'] as $name) {
            $this->assertArrayNotHasKey('Total', ProductVariant::describe(['name' => $name] + $game)['facts']);
        }
        $this->assertSame('Username akun + Nama lengkap', ProductVariant::describe(['name' => '600 Robux', 'brand' => 'Roblox', 'needs_zone' => true,
            'input_profile' => 'username', 'zone_label' => 'Nama lengkap'] + $game)['target']);
        $data = ProductVariant::describe(['name' => 'Freedom 5 GB + 3 GB Apps / 7 Hari', 'brand' => 'Indosat', 'category' => 'data', 'input_profile' => 'mobile']);
        $this->assertSame('5 GB · 3 GB', $data['facts']['Kuota tercantum']);
        $this->assertSame('7 hari', $data['facts']['Masa berlaku']);
        $this->assertSame('Nomor HP', $data['target']);
        // Tanda tambah pada paket data bukan bonus gim.
        $this->assertArrayNotHasKey('Bonus', $data['facts']);
        $this->assertSame('5 GB + 5 GB', ProductVariant::name(['name' => 'Indosat 5 GB + 5 GB', 'brand' => 'Indosat', 'category' => 'data']));
    }
}
