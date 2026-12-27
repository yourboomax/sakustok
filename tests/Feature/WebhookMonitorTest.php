<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionService;
use App\Services\WebhookMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function insert(User $member, string $ref, array $fields): void
    {
        $order = app(TransactionService::class)->create($member, [
            'sku' => 'DEV-SUCCESS', 'destination' => '00123', 'ref_id' => $ref,
        ], 'sandbox');
        DB::table('webhook_deliveries')->insert($fields + [
            'transaction_id' => $order->id, 'attempt' => 1, 'created_at' => now(),
            'url' => 'https://private.example.test/secret',
        ]);
    }

    public function test_summary_and_paginated_rows_respect_owner_literal_underscore_and_time_boundary(): void
    {
        $this->freezeTime();
        Queue::fake();
        Http::preventStrayRequests();
        $this->seed();
        $member = User::factory()->create();
        $this->insert(User::factory()->create(), 'A_OTHER', ['http_status' => 200]);
        $this->insert($member, 'AXNOT_LITERAL', ['http_status' => 200]);
        $this->insert($member, 'A_TOO_OLD', ['created_at' => now()->subDay()->subSecond(), 'http_status' => 200]);
        $this->insert($member, 'A_OK', ['created_at' => now()->subDay(), 'http_status' => 299]);
        $this->insert($member, 'A_CLOSED', ['outcome' => 'superseded']);
        $this->insert($member, 'A_WAIT', ['claim_token' => $token = (string) Str::uuid(), 'next_retry_at' => now()->addMinute()]);
        foreach (range(1, 16) as $i) {
            $this->insert($member, 'A_ERROR'.$i, ['outcome' => 'unknown']);
        }

        $monitor = app(WebhookMonitor::class);
        $filters = ['ref' => 'A_', 'mode' => 'sandbox', 'hours' => '24', 'result' => 'attention'];
        $data = $monitor->search($member->id, $filters);
        $this->assertEquals(['ok' => 1, 'closed' => 1, 'waiting' => 1, 'attention' => 16], $data['counts']->all());
        $this->assertSame(16, $data['attempts']->total());
        $this->assertSame(15, $data['attempts']->count());
        $this->assertStringContainsString('Penerimaan belum pasti', $data['attempts']->first()->hint);
        $this->assertSame(0, $monitor->search($member->id, ['mode' => 'production'])['attempts']->total());
        $this->actingAs($member)->get(route('integration.monitor', [...$filters, 'page' => 2]))
            ->assertOk()->assertSee('16 pengiriman sesuai filter')->assertSee('A_ERROR1')
            ->assertDontSee(['A_ERROR2', 'A_OTHER', 'AXNOT_LITERAL', 'A_TOO_OLD', 'private.example.test'])
            ->assertViewHas('attempts', function ($rows) use ($filters) {
                parse_str(parse_url($rows->previousPageUrl(), PHP_URL_QUERY), $query);

                $this->assertEquals([...$filters, 'page' => '1'], $query);

                return $rows->count() === 1;
            });
        $this->get(route('integration.monitor', [...$filters, 'result' => 'waiting']))
            ->assertOk()->assertSee(['A_WAIT', 'Sedang diproses'])->assertDontSee([$token, 'Kirim ulang sekarang', 'private.example.test']);
        $this->get(route('integration.monitor', ['ref' => '%']))->assertUnprocessable()->assertDontSee('A_WAIT');
        Http::assertNothingSent();
    }
}
