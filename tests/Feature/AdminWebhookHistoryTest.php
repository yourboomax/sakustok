<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminWebhookHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    private Transaction $order;

    private string $url;

    private string $event;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create();
        $this->order = $this->order('WEBHOOK-A');
        $this->event = (string) Str::uuid();
        $this->url = route('admin.transactions.show', $this->order);
    }

    private function order(string $reference): Transaction
    {
        return app(TransactionService::class)->create($this->member, [
            'ref_id' => $reference, 'sku' => 'TEST-SUCCESS', 'destination' => '00123',
        ], 'sandbox');
    }

    private function attempt(int $number, array $fields): void
    {
        DB::table('webhook_deliveries')->insert($fields + [
            'transaction_id' => $this->order->id, 'attempt' => $number,
            'url' => 'https://private.example.test/do-not-display', 'event_id' => $this->event,
        ]);
    }

    public function test_only_verified_active_admin_sees_projected_fields_and_wib_times(): void
    {
        $this->attempt(1, ['event_id' => $event = (string) Str::uuid(), 'outcome' => 'failed',
            'http_status' => 503, 'post_started_at' => '2026-12-18 18:02:03']);
        $this->attempt(2, ['claim_token' => $token = (string) Str::uuid(), 'next_retry_at' => '2026-12-18 18:03:03']);
        $this->attempt(3, ['delivered_at' => '2026-12-18 18:04:03', 'http_status' => 204, 'outcome' => 'delivered']);
        $this->attempt(1, ['transaction_id' => $this->order('WEBHOOK-B')->id, 'event_id' => $other = (string) Str::uuid()]);
        $this->get($this->url)->assertNotFound();
        foreach ([$this->member, User::factory()->create(['role' => 'admin', 'status' => 'frozen'])] as $denied) {
            $this->actingAs($denied)->get($this->url.'?retry_only=1')->assertForbidden()->assertDontSee($event);
        }
        $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']))->get($this->url)
            ->assertRedirect(route('verification.notice'));
        $response = $this->actingAs($this->admin)->get($this->url)->assertOk()
            ->assertSee(['Event 1', 'Event 2', 'ID event', 'Hasil', 'POST dimulai', 'Diterima', 'Jadwal kirim', 'Token klaim', 'Perlu kirim ulang',
                $event, 'HTTP 503', 'failed', 'HTTP 204', 'delivered', substr($token, 0, 8).'…',
                '19/12/2026 01:02:03 WIB', '19/12/2026 01:03:03 WIB', '19/12/2026 01:04:03 WIB'])
            ->assertDontSee([$other, $token, substr($token, -12), 'private.example.test', 'do-not-display']);
        $this->assertCount(3, $response->viewData('webhooks'));
        foreach ($response->viewData('webhooks') as $row) {
            $this->assertArrayNotHasKey('url', (array) $row);
            $this->assertArrayNotHasKey('claim_token', (array) $row);
        }
        $this->getJson($this->url.'?retry_only=bad')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_filter_shows_only_the_last_unresolved_failure_and_does_not_requeue(): void
    {
        $this->attempt(1, ['http_status' => 500, 'outcome' => 'failed']);
        $this->attempt(2, ['http_status' => 503, 'outcome' => 'failed']);
        $this->actingAs($this->admin)->get($this->url.'?retry_only=1')->assertOk()->assertSee('HTTP 503')
            ->assertDontSee('HTTP 500')->assertViewHas('webhooks', fn ($rows) => $rows->count() === 1);
        $this->get($this->url.'?retry_only=0')->assertSeeInOrder(['HTTP 500', 'HTTP 503']);
        $this->assertDatabaseCount('webhook_deliveries', 2);
        Queue::assertNotPushed(DispatchMemberWebhook::class);
        Http::assertNothingSent();
    }

    public function test_earlier_acceptance_protects_against_later_stale_failures_including_legacy_rows(): void
    {
        $this->actingAs($this->admin)->get($this->url)->assertSee('Belum ada percobaan webhook.');
        $this->attempt(1, ['http_status' => 204]);
        $this->attempt(2, ['http_status' => 502]);
        $this->get($this->url.'?retry_only=1')->assertDontSee('HTTP 502')->assertSee('Tidak ada kegagalan yang sesuai filter.');
        DB::table('webhook_deliveries')->where('attempt', 1)->update(['http_status' => 503]);
        $this->get($this->url.'?retry_only=1')->assertSee('HTTP 502')->assertDontSee('HTTP 503');
    }

    #[TestWith([['delivered_at' => '2026-12-18 18:00:00']])]
    #[TestWith([['http_status' => 202]])]
    #[TestWith([['next_retry_at' => '2026-12-19 18:00:00']])]
    #[TestWith([['claim_token' => '12345678-1234-4234-a234-123456789012']])]
    #[TestWith([['outcome' => 'confirmed']])]
    #[TestWith([['outcome' => 'unknown']])]
    #[TestWith([['outcome' => 'superseded']])]
    #[TestWith([['outcome' => 'cancelled']])]
    public function test_received_active_or_uncertain_event_is_not_a_retry_candidate(array $fields): void
    {
        $this->attempt(1, ['http_status' => 500, 'outcome' => 'failed']);
        $this->attempt(2, $fields);
        $this->actingAs($this->admin)->get($this->url.'?retry_only=1')->assertOk()
            ->assertSee('Tidak ada kegagalan yang sesuai filter.')->assertDontSee('HTTP 500');
    }
}
