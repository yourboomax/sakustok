<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicLaunchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
    }

    public function test_development_configuration_never_sells_the_test_catalog_from_the_live_api(): void
    {
        config(['app.env' => 'local', 'h2h.driver' => 'digiflazz', 'h2h.testing' => true,
            'h2h.username' => 'test-buyer', 'h2h.key' => 'test-only']);
        $member = User::factory()->create();
        $key = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $body = '';
        $timestamp = (string) now()->timestamp;
        $response = $this->call('GET', '/api/v1/products', [], [], [], [
            'HTTP_X_API_KEY' => $key['key'], 'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, $key['secret']),
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response->assertOk()->assertJsonPath('meta.mode', 'production')->assertJsonPath('meta.count', 0);
        $this->get('/')->assertOk()->assertDontSee('Mode demo');
        $this->actingAs($member)->get('/beli')->assertOk()->assertSee('Pembelian belum tersedia')
            ->assertDontSee('DEMO-ML86')->assertDontSee('86 Diamonds');
        $this->get('/deposit')->assertOk()->assertSee('Deposit belum tersedia');
        $this->get('/dashboard')->assertOk()->assertDontSee('Rp100.000')->assertDontSee('86 Diamonds');
        $this->get('/produk')->assertOk()->assertDontSee('Mobile Legends')->assertDontSee('86 Diamonds')->assertDontSee('TEST-SUCCESS');
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_production_redirects_http_to_https_so_session_cookies_survive(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('http://sakustok.id/register?ref=a')->assertStatus(301)->assertRedirect('https://sakustok.id/register?ref=a');
        $this->post('http://sakustok.id/register', ['email' => 'x@example.test'])->assertStatus(301);
        $this->assertDatabaseCount('users', 0);
        $this->get('https://sakustok.id/register')->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
            ->assertSee('action="https://sakustok.id/register"', false);
        $this->app->detectEnvironment(fn () => 'local');
        $this->get('http://localhost/register')->assertOk();
    }

    public function test_without_supplier_credentials_the_staging_domain_is_unavailable(): void
    {
        config(['app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://sakustok.id',
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => null,
            'h2h.key' => null, 'h2h.callback_secret' => null,
            'h2h.tripay' => ['merchant' => null, 'key' => null, 'private_key' => null,
                'live' => false, 'minimum' => 10000, 'methods' => ['QRIS' => 'QRIS']]]);
        $this->get('/')->assertOk()->assertDontSee('Mode demo');
        $member = User::factory()->create();
        $key = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $timestamp = (string) now()->timestamp;
        $body = '';
        $this->call('GET', '/api/v1/products', [], [], [], [
            'HTTP_X_API_KEY' => $key['key'], 'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, $key['secret']),
            'HTTP_ACCEPT' => 'application/json',
        ])->assertOk()->assertJsonPath('meta.mode', 'production')->assertJsonPath('meta.count', 0);
        $this->actingAs($member)->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('h2h');
        try {
            app(TransactionService::class)->create($member, [
                'ref_id' => 'STAGING-1', 'sku' => 'ML86', 'destination' => '123456',
            ], 'production', 'api');
            $this->fail('Tidak boleh memesan dari staging tanpa kredensial pemasok.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }
}
