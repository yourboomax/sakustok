<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\LogRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class LogRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_and_deletion_use_the_same_strict_cutoffs_and_protect_history(): void
    {
        $this->freezeSecond();
        $this->seed();
        $user = User::factory()->create();
        $old = now()->subYears(5);
        $transaction = [
            'user_id' => $user->id, 'product_id' => Product::firstOrFail()->id,
            'sku' => 'ML86', 'destination' => '12345', 'price' => 19500, 'cost' => 19000, 'max_cost' => 19500,
            'status' => 'success', 'mode' => 'production', 'environment' => 'mock', 'created_at' => $old,
        ];
        $order = DB::table('transactions')->insertGetId(['trx_id' => 'TRX-1', 'ref_id' => 'REF-1'] + $transaction);
        $retryOrder = DB::table('transactions')->insertGetId(['trx_id' => 'TRX-2', 'ref_id' => 'REF-2'] + $transaction);
        DB::table('audit_logs')->insert([
            'action' => 'settings.updated', 'subject_type' => 'settings', 'subject_id' => 0, 'after' => '{}', 'created_at' => $old,
        ]);
        DB::table('balance_mutations')->insert([
            'user_id' => $user->id, 'type' => 'purchase', 'amount' => -19500, 'balance_after' => 0,
            'reference_type' => 'transaction', 'reference_id' => $order, 'created_at' => $old,
        ]);
        $webhook = ['transaction_id' => $order, 'url' => 'https://example.test', 'created_at' => $old];
        $sync = ['environment' => 'mock', 'source' => 'mock', 'status' => 'success'];
        $tables = [
            'api_logs' => [90, 'created_at', [
                'method' => 'GET', 'path' => '/balance', 'status_code' => 200,
                'request' => '{}', 'response' => '{}', 'duration_ms' => 1,
            ]],
            'security_events' => [180, 'created_at', ['event' => 'login']],
            'catalog_syncs' => [180, 'created_at', $sync],
            'catalog_changes' => [30, 'created_at', [
                'product_id' => $transaction['product_id'], 'previous_status' => 'inactive', 'status' => 'active',
            ]],
            'webhook_deliveries' => [90, 'delivered_at', $webhook],
            'failed_jobs' => [30, 'failed_at', ['connection' => 'database', 'queue' => 'sync', 'payload' => '{}', 'exception' => 'error']],
        ];
        $expected = [];
        foreach ($tables as $table => [$days, $column, $row]) {
            $expected[] = [$table, $days, 1];
            foreach ([-1, 0, 1] as $offset) {
                if ($table === 'failed_jobs') {
                    $row['uuid'] = Str::uuid()->toString();
                } elseif ($table === 'webhook_deliveries') {
                    $row['attempt'] = 2 + $offset;
                    // Satu transaksi per baris: riwayat satu transaksi dihapus bersama.
                    $row['transaction_id'] = DB::table('transactions')->insertGetId(['trx_id' => 'TRX-W'.$offset, 'ref_id' => 'REF-W'.$offset] + $transaction);
                }
                $ids[$table][$offset] = DB::table($table)->insertGetId($row + [$column => now()->subDays($days)->addSeconds($offset)]);
            }
        }
        $webhook['transaction_id'] = $retryOrder;
        DB::table('webhook_deliveries')->insert($webhook + ['attempt' => 4, 'next_retry_at' => $old]);
        DB::table('webhook_deliveries')->insert($webhook + ['attempt' => 5, 'http_status' => 500]);
        DB::table('webhook_deliveries')->insert($webhook + ['attempt' => 6, 'delivered_at' => $old, 'next_retry_at' => $old]);
        DB::table('webhook_deliveries')->insert($webhook + ['attempt' => 7, 'delivered_at' => $old]);
        $version = DB::table('catalog_syncs')->insertGetId($sync + ['created_at' => $old]);
        DB::table('catalog_offers')->insert([
            'catalog_sync_id' => $version, 'source' => 'mock', 'environment' => 'mock', 'buyer_sku_code' => 'A',
            'product_name' => 'A', 'brand' => 'A', 'category' => 'A', 'seller_name' => 'A', 'cost' => 100, 'available' => true,
        ]);

        DB::enableQueryLog();
        $this->artisan('h2h:prune-logs --dry-run')
            ->expectsTable(['Tabel', 'Hari', 'Akan dihapus (simulasi)'], $expected)->assertSuccessful();
        $writes = collect(DB::getQueryLog())->reject(fn ($q) => str_starts_with($q['query'], 'select'));
        DB::disableQueryLog();
        $this->assertCount(0, $writes);
        foreach (array_keys($tables) as $table) {
            $this->assertDatabaseHas($table, ['id' => $ids[$table][-1]]);
        }
        $this->artisan('h2h:prune-logs')->expectsTable(['Tabel', 'Hari', 'Dihapus'], $expected)->assertSuccessful();
        foreach (array_keys($tables) as $table) {
            $this->assertDatabaseMissing($table, ['id' => $ids[$table][-1]]);
            $this->assertDatabaseHas($table, ['id' => $ids[$table][0]]);
            $this->assertDatabaseHas($table, ['id' => $ids[$table][1]]);
        }
        foreach ([4, 5, 6, 7] as $attempt) {
            $this->assertDatabaseHas('webhook_deliveries', ['attempt' => $attempt]);
        }
        $this->assertDatabaseHas('catalog_syncs', ['id' => $version]);
        $this->assertDatabaseHas('catalog_offers', ['catalog_sync_id' => $version]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
        $this->assertDatabaseHas('balance_mutations', ['reference_id' => $order]);

        DB::table('webhook_deliveries')->where('transaction_id', $retryOrder)->update(['next_retry_at' => null]);
        $this->artisan('h2h:prune-logs')->assertSuccessful();
        $this->assertDatabaseMissing('webhook_deliveries', ['attempt' => 7]);
        $this->assertDatabaseMissing('webhook_deliveries', ['attempt' => 5]);
    }

    public function test_event_retention_keeps_groups_whole_across_the_order_chunk_boundary(): void
    {
        $this->seed();
        $member = User::factory()->create();
        $old = now()->subYears(2);
        $product = Product::firstOrFail()->id;
        for ($i = 0; $i < 201; $i++) {
            $id = DB::table('transactions')->insertGetId([
                'trx_id' => 'TRX-C'.$i, 'ref_id' => 'REF-C'.$i, 'user_id' => $member->id, 'product_id' => $product,
                'sku' => 'ML86', 'destination' => '12345', 'price' => 19500, 'cost' => 19000, 'max_cost' => 19500,
                'status' => 'success', 'mode' => 'production', 'environment' => 'mock', 'created_at' => $old,
            ]);
            $row = ['transaction_id' => $id, 'url' => 'https://example.test', 'created_at' => $old, 'event_id' => (string) Str::uuid()];
            DB::table('webhook_deliveries')->insert($row + ['attempt' => 1, 'http_status' => 500]);
            DB::table('webhook_deliveries')->insert($row + ['attempt' => 2, 'delivered_at' => $old]);
        }
        $this->assertDatabaseCount('webhook_deliveries', 402);
        app(LogRetention::class)->prune([], false);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_overrides_are_temporary_validated_before_any_delete_and_batched(): void
    {
        $row = ['event' => 'login', 'created_at' => now()->subDays(8)];
        foreach (array_chunk(array_fill(0, 1001, $row), 100) as $batch) {
            DB::table('security_events')->insert($batch);
        }
        $this->artisan('h2h:prune-logs --security-events=7 --failed-jobs=6')->assertFailed();
        $this->artisan('h2h:prune-logs --security-events=7.5')->assertFailed();
        $this->artisan('h2h:prune-logs --security-events')->assertFailed();
        $this->assertDatabaseCount('security_events', 1001);

        DB::enableQueryLog();
        $this->artisan('h2h:prune-logs --security-events=7')->assertSuccessful();
        $deletes = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'delete from'));
        DB::disableQueryLog();
        $this->assertCount(2, $deletes);
        $this->assertDatabaseCount('security_events', 0);
        $this->assertSame(LogRetention::DEFAULTS, app(LogRetention::class)->days());
    }

    public function test_invalid_stored_limits_cannot_expand_the_allowlist_or_bypass_the_minimum(): void
    {
        DB::table('security_events')->insert(['event' => 'login', 'created_at' => now()->subYear()]);
        foreach (['audit_logs' => 7, 'balance_mutations' => 7, 'failed_jobs' => 6] as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => 'log_retention_days'], [
                'value' => json_encode([$key => $value] + LogRetention::DEFAULTS),
            ]);
            $this->artisan('h2h:prune-logs')->assertFailed();
            $this->assertDatabaseCount('security_events', 1);
        }
    }

    public function test_only_admin_with_password_and_reason_can_set_audited_limits(): void
    {
        $days = ['security_events' => 7] + LogRetention::DEFAULTS;
        $input = ['days' => $days, 'reason' => 'Kebijakan operasional', 'password' => 'password'];
        $url = '/admin/pengaturan/retensi-log';
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->post($url, $input)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/pengaturan')->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('Retensi log')->assertSee('days[security_events]');
        $this->post($url, ['password' => 'salah'] + $input)->assertSessionHasErrors('password');
        $this->post($url, ['reason' => ''] + $input)->assertSessionHasErrors('reason');
        $this->post($url, ['days' => array_fill_keys(array_keys($days), 6)] + $input)
            ->assertSessionHasErrors(array_map(fn ($table) => "days.$table", array_keys($days)));
        $this->assertDatabaseMissing('settings', ['key' => 'log_retention_days']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'log_retention.updated']);

        $this->post($url, $input)->assertSessionHas('notice');
        $audit = DB::table('audit_logs')->where('action', 'log_retention.updated')->sole();
        $this->assertEquals($admin->id, $audit->actor_id);
        $this->assertEquals(LogRetention::DEFAULTS, json_decode($audit->before, true));
        $this->assertEquals($days + ['reason' => $input['reason']], json_decode($audit->after, true));
        $id = DB::table('security_events')->insertGetId(['event' => 'login', 'created_at' => now()->subDays(8)]);
        $this->artisan('h2h:prune-logs')->assertSuccessful();
        $this->assertDatabaseMissing('security_events', ['id' => $id]);
    }

    public function test_audit_failure_rolls_back_the_retention_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $service = app(LogRetention::class);
        $initial = ['api_logs' => 120] + LogRetention::DEFAULTS;
        $service->update($admin, $initial, 'Pengaturan awal');
        $failure = new RuntimeException('Audit tidak tersedia');
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use ($failure) {
            if (str_starts_with($sql, 'insert into '.$connection->getQueryGrammar()->wrapTable('audit_logs').' ')) {
                throw $failure;
            }
        });

        try {
            $service->update($admin, LogRetention::DEFAULTS, 'Kembali ke bawaan');
            $this->fail('Perubahan tanpa audit harus dibatalkan.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }

        $this->assertEquals($initial, $service->days());
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_schedule_runs_daily_without_overlap(): void
    {
        $event = collect(Schedule::events())->sole(fn ($event) => str_contains((string) $event->command, 'h2h:prune-logs'));
        $this->assertSame('30 2 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }
}
