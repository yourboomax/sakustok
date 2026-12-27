<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IntegrationToolsTest extends TestCase
{
    use RefreshDatabase;

    private const PLAY = '/integrasi/playground';

    private const MONITOR = '/integrasi/webhook';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();
    }

    public function test_simulation_is_session_only_and_cannot_touch_real_state(): void
    {
        $user = User::factory()->create();
        $issued = app(CredentialService::class)->issue($user, 'production', [], 'https://private.example.com/hidden');
        $before = DB::table('api_credentials')->first();
        $balances = DB::table('balances')->get();
        $this->actingAs($user)->get(self::PLAY)->assertOk()->assertDontSee('sks_prod_');
        foreach (['balance' => '1000000', 'products' => 'DEV-TIMEOUT', 'success' => 'Transaksi berhasil.',
            'failed' => 'Transaksi gagal.', 'pending' => 'Transaksi sedang diproses.'] as $action => $expected) {
            $result = $this->post(self::PLAY, compact('action'))->assertOk()->assertSee($expected)
                ->assertSee('<API_KEY_DEVELOPMENT>')->assertDontSee($issued['secret'])->assertDontSee('sks_prod_')
                ->assertDontSee('private.example.com')->viewData('result');
            $response = json_decode($result['response'], true);
            $this->assertSame($action === 'failed' ? '30' : '00', $response['code']);
            $this->assertSame(in_array($action, ['success', 'failed']), isset($result['webhook']));
            if ($ref = $result['ref']) {
                $this->assertSame($action, $response['data']['status']);
                $status = $this->post(self::PLAY, ['action' => 'status', 'ref' => $ref])->assertOk()->viewData('result');
                $this->assertSame($result['response'], $status['response']);
                $this->assertStringContainsString('GET /api/v1/transactions/'.$ref, $status['request']);
            }
        }
        $this->actingAs(User::factory()->create())->post(self::PLAY, ['action' => 'status', 'ref' => $ref])
            ->assertUnprocessable()->assertDontSee($ref);
        $this->assertEquals($before, DB::table('api_credentials')->sole());
        $this->assertEquals($balances, DB::table('balances')->where('user_id', $user->id)->get());
        foreach (['transactions', 'balance_mutations', 'webhook_deliveries', 'transaction_attempts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_auth_validation_and_account_rate_limit(): void
    {
        $this->get(self::PLAY)->assertRedirect();
        $this->get(self::MONITOR)->assertRedirect();
        $this->actingAs(User::factory()->unverified()->create())->post(self::PLAY)->assertRedirect();
        $this->actingAs(User::factory()->create());
        foreach ([['action' => 'send'], ['action' => ['success']], ['mode' => 'production'], ['url' => 'https://evil.example'],
            ['destination' => '123'], ['action' => 'status', 'ref' => '../x']] as $input) {
            $this->post(self::PLAY, $input + ['action' => 'success'])->assertUnprocessable()->assertDontSee('evil.example');
        }
        $this->get(self::MONITOR.'?hours=-1&ref[]=x')->assertUnprocessable();
        for ($i = 6; $i < 30; $i++) {
            $this->post(self::PLAY, ['action' => 'balance'])->assertOk();
        }
        $this->post(self::PLAY, ['action' => 'success'])->assertTooManyRequests();
        $this->actingAs(User::factory()->create())->get(self::PLAY)->assertOk();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function attempt(User $user, string $ref, string $mode, array $fields): int
    {
        $order = app(TransactionService::class)->create($user, [
            'ref_id' => $ref, 'sku' => $mode === 'sandbox' ? 'DEV-SUCCESS' : 'FF70', 'destination' => '081234567890',
        ], $mode);

        return DB::table('webhook_deliveries')->insertGetId($fields + [
            'transaction_id' => $order->id, 'url' => 'https://private.example.com/hidden',
            'attempt' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_monitor_scopes_filters_redacts_and_rejects_duplicate_resends(): void
    {
        $this->seed();
        $user = User::factory()->create();
        $other = User::factory()->create();
        app(WalletService::class)->creditDeposit($user->id, 1, 100000);
        $this->attempt($other, 'OTHER', 'sandbox', ['http_status' => 204]);
        $this->attempt($user, 'REF_PROD', 'production', ['http_status' => 200]);
        $this->attempt($user, 'REF_OLD', 'sandbox', ['http_status' => 500, 'created_at' => now()->subDays(3)]);
        $this->attempt($user, 'REF_NEW', 'sandbox', ['http_status' => 503, 'outcome' => 'private-error']);
        $id = $this->attempt($user, 'WAIT', 'sandbox', ['next_retry_at' => now()->addHour()]);
        $this->actingAs($user)->get(self::MONITOR)->assertOk()->assertSee('REF_PROD')->assertSee('REF_OLD')
            ->assertDontSee('OTHER')->assertDontSee('private.example')->assertDontSee('private-error');
        $this->get(self::MONITOR.'?mode=sandbox&hours=24&ref=REF_&result=attention')->assertOk()
            ->assertSee('REF_NEW')->assertSee('HTTP 503')->assertSee('WIB')->assertDontSee('REF_PROD')
            ->assertDontSee('REF_OLD')->assertDontSee('WAIT')->assertDontSee('private-error');
        $url = self::MONITOR.'/'.$id.'/kirim-ulang';
        $this->actingAs($other)->post($url)->assertSessionHasErrors('webhook');
        $this->actingAs($user)->post($url)->assertSessionHas('notice');
        $this->post($url)->assertSessionHasErrors('webhook');
        DB::table('webhook_deliveries')->where('id', $id)->update(['next_retry_at' => now()->addHour(), 'claim_token' => 'secret-claim']);
        $this->get(self::MONITOR)->assertDontSee('secret-claim');
        $this->post($url)->assertSessionHasErrors('webhook');
        Queue::assertPushed(DispatchMemberWebhook::class, 1);
        Http::assertNothingSent();
    }
}
