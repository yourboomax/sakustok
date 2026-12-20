<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_admin_can_set_site_name_and_maintenance_banner(): void
    {
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk()->assertSee('Nama situs')->assertSee('Pesan pemeliharaan');

        $this->actingAs($this->admin)->post('/admin/pengaturan', [
            'min_deposit' => 15000, 'default_margin' => 500, 'password' => 'password',
            'site_name' => 'SakuStok Reseller', 'maintenance_banner' => '',
            'maintenance_message' => 'Sinkron katalog pukul 23.00 WIB.',
        ])->assertSessionHas('notice');

        $this->assertSame('SakuStok Reseller', DB::table('settings')->where('key', 'site_name')->value('value'));
        $this->get('/')->assertOk()->assertSee('Pemeliharaan: Sinkron katalog pukul 23.00 WIB.')->assertSee('alt="SakuStok Reseller"', false);
    }

    public function test_blank_values_remove_banner_and_site_name(): void
    {
        DB::table('settings')->insert([['key' => 'site_name', 'value' => 'X'], ['key' => 'maintenance_message', 'value' => 'Y']]);

        $this->actingAs($this->admin)->post('/admin/pengaturan', [
            'min_deposit' => 10000, 'default_margin' => 500, 'password' => 'password',
            'site_name' => '', 'maintenance_message' => '',
        ])->assertSessionHas('notice');

        $this->assertNull(DB::table('settings')->where('key', 'site_name')->value('value'));
        $this->assertNull(DB::table('settings')->where('key', 'maintenance_message')->value('value'));
        $this->get('/')->assertOk()->assertDontSee('Pemeliharaan:');
    }

    public function test_site_name_is_length_limited(): void
    {
        $this->actingAs($this->admin)->post('/admin/pengaturan', [
            'min_deposit' => 10000, 'default_margin' => 500, 'password' => 'password',
            'site_name' => str_repeat('a', 61), 'maintenance_message' => str_repeat('b', 301),
        ])->assertSessionHasErrors(['site_name', 'maintenance_message']);
    }
}
