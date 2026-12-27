<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const INPUT = [
        'modal' => 10000, 'biaya' => 100, 'minimum' => 200, 'kenaikan' => 301,
        'unit' => 'rupiah', 'member' => 300, 'reseller' => 299, 'vip' => 0,
    ];

    public function test_only_admin_can_view_or_calculate(): void
    {
        $url = route('admin.simulation');
        $this->get($url)->assertNotFound();
        $this->post($url, self::INPUT)->assertNotFound();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->post($url, self::INPUT)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($url)->assertOk()->assertSee('Hasil perhitungan tidak mengubah harga jual');
        $response = $this->post($url, self::INPUT)->assertOk()->assertSee('Memenuhi margin minimum')
            ->assertSee('Di bawah minimum')->assertSee('Rugi');
        $result = $response->viewData('result');
        $this->assertSame(10300, $result['floor']);
        $this->assertCount(3, $result['rows']);
        $this->assertSame([200, 199, -100], array_column($result['rows'], 'profit'));
        $this->assertSame(-101, $result['rows']['Member']['after']);
    }

    public function test_percentages_round_up_and_zero_minimum_allows_break_even(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.simulation'), [
                'unit' => 'persen', 'modal' => 10001, 'member' => '1,01', 'reseller' => '0.01',
                'vip' => 0, 'mitra' => 100, 'biaya' => 0, 'minimum' => 0, 'kenaikan' => 0,
            ])->assertOk()->assertDontSee('Tidak layak')
            ->assertViewHas('result', fn ($result) => array_column($result['rows'], 'price') === [10103, 10003, 10001, 20002]);
    }

    public function test_unknown_cost_requires_manual_input_and_limits_are_enforced(): void
    {
        $this->seed();
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $product->sellers()->update(['is_blocked' => true]);
        $url = route('admin.simulation', $product);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($url)->assertOk()->assertSee('Modal tidak diketahui');
        $this->post($url, self::INPUT)->assertOk()->assertSee('Usulan Rp10.300');
        $this->get($url)->assertDontSee('Usulan Rp10.300');
        foreach ([
            ['modal', null], ['modal', 0], ['biaya', -1], ['minimum', 1000000001],
            ['kenaikan', '99999999999999999999'], ['member', '1.2'], ['vip', 10000000000],
            ['unit', 'lain'], ['mitra', -1], ['modal', 10000000000],
        ] as [$field, $value]) {
            $this->post($url, [$field => $value] + self::INPUT)->assertSessionHasErrors($field);
        }
        foreach (['100.01', '1e2', '-1', '0.001', '101'] as $percent) {
            $this->post($url, ['unit' => 'persen', 'member' => $percent] + self::INPUT)->assertSessionHasErrors('member');
        }
        $product->update(['environment' => 'sandbox']);
        $this->get($url)->assertNotFound();
    }
}
