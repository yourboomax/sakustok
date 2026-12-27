<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegionAndAuthenticatorTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private const PATH = '/alat/cek-region-mlbb';

    private const CHECK = ['action' => 'check', 'player' => '00123459', 'zone' => '0123'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Http::preventStrayRequests();
        config(['h2h.mlbb.enabled' => false, 'h2h.mlbb.username' => null, 'h2h.mlbb.secret' => null]);
        $this->member = User::factory()->create(['role' => 'member', 'h2h_level' => 'special']);
    }

    public function test_disabled_lookup_has_only_an_explicit_example_that_cannot_become_an_order(): void
    {
        $this->get(self::PATH)->assertRedirectToRoute('login');
        $this->actingAs($this->member)->get(self::PATH)->assertOk()->assertSee('Lihat contoh hasil')
            ->assertDontSee('name="player"', false);
        $this->post(self::PATH, self::CHECK)->assertSessionHasErrors('h2h');
        $this->post(self::PATH, ['action' => 'sample'] + self::CHECK)->assertRedirect();
        $this->get(self::PATH)->assertOk()->assertSee('Pemain Contoh')->assertDontSee('00123459')->assertDontSee('Pilih produk');
        $this->post(self::PATH.'/pilih', ['selection' => session('mlbb.result.selection')])->assertSessionHasErrors('player');
        $this->assertDatabaseCount('transactions', 0);
        Http::assertNothingSent();
    }

    private function configure(): void
    {
        config(['h2h.mlbb.enabled' => true, 'h2h.mlbb.username' => 'rc-demo',
            'h2h.mlbb.secret' => 'unit-test-region', 'h2h.key' => 'private-supplier']);
    }

    public function test_live_contract_validates_target_caches_for_two_minutes_and_prefills_only_verified_mlbb(): void
    {
        $this->configure();
        Http::fake(function (Request $request) {
            $this->assertSame('https://mimihmarket.com/api/v1/ml-region', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame('00123459', $request['user_id']);
            $this->assertSame('0123', $request['zone_id']);
            $this->assertSame(md5('rc-demounit-test-region'.$request['ref_id']), $request['sign']);
            $this->assertStringNotContainsString('private-supplier', $request->body());
            $this->assertStringNotContainsString('unit-test-region', $request->body());

            return Http::response(['data' => [
                'rc' => '00', 'status' => 'Sukses', 'ref_id' => $request['ref_id'], 'sandbox' => false,
                'nickname' => 'UjiPemain', 'region' => 'Malaysia', 'country_code' => 'MY',
                'message' => 'other-private-info', 'wa' => 'contact-private',
            ]]);
        });
        $this->actingAs($this->member)->get(self::PATH)->assertSee('Cek akun');
        $this->post(self::PATH, ['player' => 'abc'] + self::CHECK)->assertSessionHasErrors('player');
        $this->post(self::PATH, self::CHECK)->assertRedirect();
        $older = session('mlbb.result.selection');
        $this->post(self::PATH, self::CHECK)->assertRedirect();
        $selection = session('mlbb.result.selection');
        $this->assertNotSame($older, $selection);
        $this->delete(self::PATH, ['selection' => $older])->assertSessionHas('mlbb.result.selection', $selection);
        $this->post(self::PATH.'/pilih', ['selection' => $older])->assertSessionHasErrors('player')
            ->assertSessionHas('mlbb.result.selection', $selection);
        $this->post(self::PATH.'/pilih')->assertSessionHasErrors('player');
        $this->get(self::PATH)->assertOk()->assertSee('UjiPemain')->assertSee('Malaysia (MY)')
            ->assertDontSee('other-private-info')->assertDontSee('contact-private');
        Http::assertSentCount(1);
        $response = $this->post(self::PATH.'/pilih', ['zone' => '9999', 'selection' => $selection])->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringNotContainsString('00123459', $url);
        // Akun Malaysia tidak boleh diam-diam diarahkan ke paket Indonesia.
        $this->assertStringContainsString('region=my', $url);
        $this->get($url)->assertOk()->assertSee('value="00123459"', false)->assertSee('value="0123"', false)
            ->assertSee('terdaftar di Malaysia, sedangkan paket di bawah untuk Indonesia');
        $this->get($url)->assertDontSee('value="00123459"', false);
        $this->post(self::PATH, self::CHECK);
        $this->post(self::PATH.'/pilih', ['selection' => session('mlbb.result.selection')])->assertRedirect();
        $this->get($url)->assertDontSee('value="00123459"', false);
        $this->post(self::PATH, self::CHECK);
        $this->travel(121)->seconds();
        $this->post(self::PATH.'/pilih', ['selection' => session('mlbb.result.selection')])->assertSessionHasErrors('player');
        $this->post(self::PATH, self::CHECK);
        Http::assertSentCount(2);
        $this->delete(self::PATH, ['selection' => session('mlbb.result.selection')])->assertRedirect();
        $this->get(self::PATH)->assertDontSee('UjiPemain');
        $this->assertSame(0, app(WalletService::class)->amount($this->member->id));
        $this->assertTrue($this->member->refresh()->isSpecial());
        $this->assertDatabaseCount('transactions', 0);
    }

    public static function unavailable(): array
    {
        return [['ref'], ['sandbox'], ['failed'], ['invalid'], ['timeout'], ['redirect'], ['http'], ['badjson']];
    }

    #[DataProvider('unavailable')]
    public function test_inconclusive_or_untrusted_replies_are_not_displayed_or_reused(string $case): void
    {
        $this->configure();
        if ($case === 'timeout') {
            Http::fake(['*' => Http::failedConnection()]);
        } else {
            Http::fake(function (Request $request) use ($case) {
                if ($case === 'redirect') {
                    return Http::response('', 302, ['Location' => 'https://other.example/']);
                }
                $data = [
                    'rc' => $case === 'failed' ? '54' : '00', 'status' => 'Sukses',
                    'ref_id' => $case === 'ref' ? 'other-user' : $request['ref_id'],
                    'sandbox' => $case === 'sandbox', 'nickname' => 'PrivateDemo',
                    'region' => $case === 'invalid' ? 'wa.me/000' : 'Indonesia', 'country_code' => 'ID',
                ];

                return Http::response($case === 'badjson' ? 'not json' : ['data' => $data], $case === 'http' ? 500 : 200);
            });
        }
        $this->actingAs($this->member)->from(self::PATH)->post(self::PATH, self::CHECK)
            ->assertSessionHasErrors('h2h')->assertSessionMissing('mlbb.result');
        $this->get(self::PATH)->assertOk()->assertDontSee('PrivateDemo')->assertDontSee('wa.me/000');
    }

    public function test_credentials_cannot_reuse_the_purchase_key_and_otp_screen_has_no_data_channel(): void
    {
        $this->configure();
        config(['h2h.mlbb.secret' => 'private-supplier']);
        $this->actingAs($this->member)->post(self::PATH, self::CHECK)->assertSessionHasErrors('h2h');
        Http::assertNothingSent();
        $response = $this->get('/alat/2fa-live')->assertOk()->assertDontSee('<form', false)
            ->assertDontSee('name="secret"', false)->assertDontSee('resources/js/app.js')->assertSee('local-generate')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'none'", $csp);
        $this->assertStringContainsString("form-action 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-', $csp);
        $this->post('/alat/2fa-live')->assertStatus(405);
    }
}
