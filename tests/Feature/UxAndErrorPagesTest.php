<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UxAndErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['email_verified_at' => now()])->save();
        app(WalletService::class)->creditDeposit($user->id, 1, 50000);

        return $user;
    }

    public function test_buy_page_confirms_before_debiting(): void
    {
        $html = $this->actingAs($this->member())->get('/beli?layanan=game&brand=Mobile%20Legends')->assertOk()->getContent();
        $this->assertStringContainsString('Konfirmasi pesanan', $html);
        $this->assertStringContainsString('Ya, bayar sekarang', $html);
        $this->assertStringContainsString('Periksa lagi', $html);
        // Form tidak lagi langsung terkirim: submit ditahan sampai konfirmasi.
        $this->assertStringContainsString('x-on:submit.prevent', $html);
        $this->assertStringNotContainsString('@submit="sent = true"', $html);
    }

    public function test_balance_after_matches_locked_balance_under_sequence(): void
    {
        $user = $this->member();
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($user->id, 2, 1500);
        $order = app(TransactionService::class)->create($user, [
            'ref_id' => 'INV-LOCK-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ], 'production', 'panel');

        $rows = DB::table('balance_mutations')->where('user_id', $user->id)->orderBy('id')->get(['type', 'amount', 'balance_after']);
        $this->assertGreaterThanOrEqual(3, $rows->count());
        $this->assertSame(51500 - $order->price, (int) $rows->last()->balance_after);
        // Rantai ledger harus konsisten: tiap balance_after = sebelumnya + amount.
        $running = 0;
        foreach ($rows as $row) {
            $running += (int) $row->amount;
            $this->assertSame($running, (int) $row->balance_after, "Mutasi {$row->type} tidak konsisten.");
        }
        $this->assertSame(51500 - $order->price, $wallet->amount($user->id));
    }

    public function test_custom_error_pages_are_branded_and_indonesian(): void
    {
        // 404 dan 403 diuji lewat route nyata. Halaman galat dirender tanpa sesi dan basis data, seperti saat keduanya bermasalah.
        DB::enableQueryLog();
        foreach (['403' => 'Akses ditolak', '404' => 'Halaman tidak ditemukan', '419' => 'Sesi kedaluwarsa',
            '429' => 'Terlalu banyak permintaan', '500' => 'Terjadi kesalahan', '503' => 'Layanan sedang tidak tersedia'] as $code => $title) {
            $html = view('errors.'.$code)->render();
            $this->assertStringContainsString('<h1>'.$title.'</h1>', $html);
            $this->assertStringContainsString('noindex,nofollow', $html);
            $this->assertSame(1, substr_count(strtolower($html), '<h1'));
            $this->assertStringNotContainsString('<form', $html);
        }
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_not_found_route_renders_custom_page(): void
    {
        $this->get('/halaman-yang-tidak-ada')->assertNotFound()->assertSeeText('Halaman tidak ditemukan');
    }

    public function test_forbidden_page_uses_custom_error_for_member(): void
    {
        $this->actingAs($this->member())->get('/admin')->assertForbidden()->assertSeeText('Akses ditolak');
    }
}
