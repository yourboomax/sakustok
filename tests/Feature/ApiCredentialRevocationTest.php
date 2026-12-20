<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\User;
use App\Services\CredentialService;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiCredentialRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = 'database/migrations/2026_12_20_000002_add_revocation_to_api_credentials.php';

    public function test_existing_credential_with_null_revoked_at_is_active_and_hides_secrets(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], 'https://example.com/hook');

        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();

        $this->assertNull($credential->revoked_at);
        $this->assertNull($credential->revoked_reason);
        $this->assertFalse($credential->isRevoked());
        $this->assertTrue($credential->isActive());
        $this->assertNotSame($credential->isRevoked(), $credential->isActive());

        $serialized = $credential->toArray();
        $this->assertArrayNotHasKey('api_key_hash', $serialized);
        $this->assertArrayNotHasKey('api_key_prefix', $serialized);
        $this->assertArrayNotHasKey('secret', $serialized);
    }

    public function test_credential_with_revoked_at_is_revoked_and_casts_timestamp(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10'], null);
        $revokedAt = now()->startOfSecond();

        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();
        $credential->forceFill([
            'revoked_at' => $revokedAt,
            'revoked_reason' => 'Rotasi berkala',
        ])->save();

        $reloaded = $credential->fresh();

        $this->assertInstanceOf(CarbonInterface::class, $reloaded->revoked_at);
        $this->assertTrue($reloaded->revoked_at->equalTo($revokedAt));
        $this->assertSame('Rotasi berkala', $reloaded->revoked_reason);
        $this->assertTrue($reloaded->isRevoked());
        $this->assertFalse($reloaded->isActive());
        $this->assertNotSame($reloaded->isRevoked(), $reloaded->isActive());
    }

    public function test_unique_user_mode_constraint_is_preserved(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], null);

        $this->expectException(QueryException::class);

        DB::table('api_credentials')->insert([
            'user_id' => $user->id,
            'mode' => 'sandbox',
            'api_key_hash' => hash('sha256', 'duplicate-key-test'),
            'api_key_prefix' => 'sks_test_duplic',
            'secret' => encrypt(str_repeat('a', 64)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_revocation_migration_up_and_down_only_affects_new_columns(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], 'https://example.com/webhook');
        $original = DB::table('api_credentials')->where('user_id', $user->id)->first();

        $expectedBaseColumns = [
            'id',
            'user_id',
            'mode',
            'api_key_hash',
            'api_key_prefix',
            'secret',
            'ip_whitelist',
            'webhook_url',
            'last_used_at',
            'created_at',
            'updated_at',
        ];

        $columnsBeforeDown = collect(Schema::getColumns('api_credentials'))->keyBy('name');
        $this->assertTrue($columnsBeforeDown->has('revoked_at'));
        $this->assertTrue($columnsBeforeDown->has('revoked_reason'));
        $this->assertFalse($columnsBeforeDown->has('is_active'));
        $this->assertTrue($columnsBeforeDown['revoked_at']['nullable']);
        $this->assertTrue($columnsBeforeDown['revoked_reason']['nullable']);

        $migration = require base_path(self::MIGRATION_FILE);

        $migration->down();

        $columnsAfterDown = Schema::getColumnListing('api_credentials');
        $this->assertNotContains('revoked_at', $columnsAfterDown);
        $this->assertNotContains('revoked_reason', $columnsAfterDown);
        foreach ($expectedBaseColumns as $column) {
            $this->assertContains($column, $columnsAfterDown);
        }

        $afterDown = DB::table('api_credentials')->where('id', $original->id)->first();
        $this->assertSame($original->api_key_hash, $afterDown->api_key_hash);
        $this->assertSame($original->api_key_prefix, $afterDown->api_key_prefix);
        $this->assertSame($original->secret, $afterDown->secret);
        $this->assertSame($original->webhook_url, $afterDown->webhook_url);

        $migration->up();

        $columnsAfterUp = collect(Schema::getColumns('api_credentials'))->keyBy('name');
        $this->assertTrue($columnsAfterUp->has('revoked_at'));
        $this->assertTrue($columnsAfterUp->has('revoked_reason'));
        $this->assertFalse($columnsAfterUp->has('is_active'));
        $this->assertTrue($columnsAfterUp['revoked_at']['nullable']);
        $this->assertTrue($columnsAfterUp['revoked_reason']['nullable']);

        $hasUserModeUnique = collect(Schema::getIndexes('api_credentials'))->contains(
            fn (array $index) => ($index['unique'] ?? false) && $index['columns'] === ['user_id', 'mode']
        );
        $this->assertTrue($hasUserModeUnique);

        $restored = ApiCredential::findOrFail($original->id);
        $this->assertNull($restored->revoked_at);
        $this->assertNull($restored->revoked_reason);
        $this->assertTrue($restored->isActive());
        $this->assertFalse($restored->isRevoked());
    }
}
