<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\User;
use App\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiConnectionSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private ApiCredential $key;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->member = User::factory()->create()->refresh();
        app(CredentialService::class)->issue($this->member, 'production', ['203.0.113.10'], null);
        $this->key = $this->member->apiCredentials()->firstOrFail();
        $this->endpoint = route('credentials.update', 'production');
        $this->actingAs($this->member);
    }

    private function fields(): array
    {
        return [
            'version' => $this->key->formVersion(), 'password' => 'password',
            'ip_whitelist' => "203.0.113.12, 203.0.113.13\n203.0.113.12",
            'webhook_url' => 'https://example.org/callback/toko',
        ];
    }

    public function test_member_can_find_settings_and_save_without_rotating_or_showing_secrets(): void
    {
        $this->get(route('profile.edit'))->assertOk()->assertSee('Pengaturan API')->assertSee(route('credentials.index'));
        $fields = $this->fields();
        $original = $this->key->only(['id', 'api_key_hash', 'secret', 'api_key_prefix']);
        $this->get(route('credentials.index', ['mode' => 'production']))->assertOk()
            ->assertSeeInOrder(['API ID', 'API Key', 'Sign', 'Whitelist IP', 'Callback URL', 'API Status'])
            ->assertSee($fields['version'])->assertDontSee($original['secret'])->assertDontSee($original['api_key_hash']);
        $this->post($this->endpoint, $fields)->assertRedirect(route('credentials.index', ['mode' => 'production']))
            ->assertSessionHasNoErrors();
        $this->assertSame($original, $this->key->refresh()->only(array_keys($original)));
        $this->assertSame(['203.0.113.12', '203.0.113.13'], $this->key->ip_whitelist);
        $this->assertSame($fields['webhook_url'], $this->key->webhook_url);
        $this->assertNotSame($fields['version'], $this->key->formVersion());
        $log = DB::table('audit_logs')->where('action', 'api_credential.settings_updated')->sole();
        $this->assertSame($this->member->id, $log->actor_id);
        foreach ([$fields['webhook_url'], '203.0.113.12', $original['secret'], $original['api_key_hash']] as $private) {
            $this->assertStringNotContainsString($private, $log->before.$log->after);
        }
        $this->post($this->endpoint, [...$fields, 'webhook_url' => null])->assertSessionHasErrors('h2h');
        $this->post(route('credentials.store'), [...$fields, 'mode' => 'production'])->assertSessionHasErrors('h2h');
        $this->assertSame($fields['webhook_url'], $this->key->refresh()->webhook_url);
        $this->assertSame($original, $this->key->only(array_keys($original)));
        Http::assertNothingSent();
    }

    public function test_correct_user_password_environment_and_ip_are_required(): void
    {
        $fields = $this->fields();
        $this->post($this->endpoint, [...$fields, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post($this->endpoint, [...$fields, 'mode' => 'sandbox', 'ip_whitelist' => ''])->assertSessionHasErrors('ip_whitelist');
        $this->post($this->endpoint, [...$fields, 'ip_whitelist' => '*'])->assertSessionHasErrors('ip_whitelist.0');
        $this->post($this->endpoint, [...$fields, 'webhook_url' => 'https://example.org/?token=example'])->assertSessionHasErrors('h2h');
        $this->actingAs(User::factory()->create())->post($this->endpoint, $fields)->assertNotFound();
        $this->member->forceFill(['status' => 'frozen'])->save();
        $this->actingAs($this->member)->post($this->endpoint, $fields)->assertForbidden();
        $this->assertNull($this->key->refresh()->webhook_url);
        $this->assertSame(['203.0.113.10'], $this->key->ip_whitelist);
        Http::assertNothingSent();
    }

    public function test_old_settings_cannot_reactivate_a_revoked_key_or_overwrite_a_new_key(): void
    {
        $fields = $this->fields();
        $service = app(CredentialService::class);
        $service->revoke($this->member, 'production', null);
        $this->post($this->endpoint, $fields)->assertNotFound();
        $this->assertTrue($this->key->refresh()->isRevoked());
        $service->issue($this->member, 'production', ['203.0.113.22'], null);
        $this->post($this->endpoint, $fields)->assertSessionHasErrors('h2h');
        $this->assertSame(['203.0.113.22'], $this->key->refresh()->ip_whitelist);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'api_credential.settings_updated']);
    }
}
