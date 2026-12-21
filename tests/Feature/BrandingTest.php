<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_actions_still_submit_forms_and_balance_shortcut_remains_a_link(): void
    {
        $this->activateDeposits();
        foreach (['login' => 'masuk', 'register' => 'daftar'] as $page => $icon) {
            $this->get(route($page))->assertOk()->assertSeeInOrder([
                '<form method="POST" action="'.route($page).'"',
                'name="_token"',
                '<button type="submit"',
                "services/tombol/ikon-{$icon}.svg",
                '</button>',
                '</form>',
            ], false);
        }

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['<a href="'.route('deposits.create').'"', 'services/tombol/ikon-saldo.svg', '</a>'], false);
        $this->get(route('deposits.create'))->assertOk()
            ->assertSeeInOrder([
                '<form method="POST" action="'.route('deposits.store').'"',
                '<button type="submit"',
                'services/tombol/ikon-saldo.svg',
                '</button>',
            ], false);
    }

    public function test_public_pages_and_member_panel_reference_the_brand_assets(): void
    {
        $this->get('/')->assertOk()->assertSee('images/sakustok/sakustok-icon.svg');

        foreach (['login', 'register', 'dashboard'] as $page) {
            if ($page === 'dashboard') {
                $this->actingAs(User::factory()->create());
            }

            $this->get(route($page))->assertOk()
                ->assertSee('alt="SakuStok H2H"', false)
                ->assertSee('images/sakustok/sakustok-h2h.svg')
                ->assertSee('images/sakustok/sakustok-icon.svg');
        }

        foreach (['sakustok-h2h.svg', 'sakustok-icon.svg', 'apple-touch-icon.png'] as $file) {
            $this->assertFileExists(public_path("images/sakustok/{$file}"));
        }
    }
}
