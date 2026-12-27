<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Situs melayani reseller, jadi teks yang terlihat tidak boleh berbunyi seperti lingkungan percobaan atau memakai istilah internal. */
class InterfaceWordingTest extends TestCase
{
    use RefreshDatabase;

    private const BANNED = '/\b(?:uji\w*|diuji|menguji|pengujian|simulasi\w*|demo\b(?!-)|dummy|testing|tester|sandbox|percobaan|panel member|panel reseller|kontak admin)\b/iu';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
    }

    /** Teks yang dibaca pengunjung, termasuk label dan judul. Nilai teknis di dalam kode tidak diperiksa. */
    private function wording(string $html): string
    {
        $page = new DOMDocument;
        $page->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $nodes = (new DOMXPath($page))->query('//text()[not(ancestor::script or ancestor::style or ancestor::code or ancestor::pre)] | //@title | //@placeholder | //@aria-label | //@alt | //meta/@content');

        return implode("\n", array_filter(array_map(fn ($node) => trim($node->nodeValue), iterator_to_array($nodes))));
    }

    /** @return list<string> Semua halaman tanpa parameter wajib, supaya halaman baru ikut diperiksa. */
    private function pages(): array
    {
        $pages = [];
        foreach (Route::getRoutes() as $route) {
            $uri = preg_replace('/\/?\{\w+\?\}/', '', $route->uri());
            if (in_array('GET', $route->methods(), true) && ! str_contains($uri, '{') && ! preg_match('/^(?:api|storage|up)(?:\/|$)/', $uri)) {
                $pages[] = '/'.ltrim($uri, '/');
            }
        }
        foreach (['tentang', 'produk', 'faq', 'kontak', 'ketentuan', 'privasi', 'testimoni', 'katalog/game', 'katalog/game/mobile-legends',
            'beli?layanan=game&brand=Mobile%20Legends', 'halaman-yang-tidak-ada'] as $page) {
            $pages[] = '/'.$page;
        }

        return array_values(array_unique($pages));
    }

    private function check(array $pages, string $viewer): int
    {
        $checked = 0;
        foreach ($pages as $page) {
            $response = $this->get($page);
            if (! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html') || $response->isRedirect() || ! is_string($response->getContent())) {
                continue;
            }
            preg_match_all(self::BANNED, $this->wording($response->getContent()), $found);
            $this->assertSame([], array_values(array_unique($found[0])), $viewer.' '.$page);
            $checked++;
        }

        return $checked;
    }

    public function test_guest_pages_read_like_a_live_service(): void
    {
        $this->assertGreaterThan(15, $this->check($this->pages(), 'Tamu'));
    }

    public function test_member_pages_read_like_a_live_service(): void
    {
        $member = User::factory()->create(['name' => 'Rani', 'email' => 'rani@example.com']);
        app(WalletService::class)->creditDeposit($member->id, 1, 100000);
        $order = app(TransactionService::class)->create($member, ['ref_id' => 'INV-1', 'sku' => 'FF70', 'destination' => '12345678'], 'production', 'panel');
        app(TransactionProcessor::class)->process($order->id);
        $this->actingAs($member);
        $this->assertGreaterThan(40, $this->check([...$this->pages(), '/riwayat/'.$order->id], 'Member'));
        foreach (['balance', 'products', 'success', 'failed', 'pending'] as $action) {
            $html = $this->post('/integrasi/playground', compact('action'))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression(self::BANNED, $this->wording($html), 'Playground '.$action);
        }
    }

    public function test_admin_pages_read_like_a_live_service(): void
    {
        $member = User::factory()->create(['name' => 'Rani', 'email' => 'rani@example.com']);
        app(WalletService::class)->creditDeposit($member->id, 1, 100000);
        $order = app(TransactionService::class)->create($member, ['ref_id' => 'INV-1', 'sku' => 'FF70', 'destination' => '12345678'], 'production', 'panel');
        app(TransactionProcessor::class)->process($order->id);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'name' => 'Rani', 'email' => 'admin@example.com']));
        $pages = array_filter($this->pages(), fn (string $page) => str_starts_with($page, '/admin'));
        $this->assertGreaterThan(20, $this->check([...$pages, '/admin/transaksi/'.$order->id, '/admin/member/'.$member->id, '/admin/produk/'.$order->product_id], 'Admin'));
    }
}
