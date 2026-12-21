<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class FraudLogScope
{
    public object $alert;

    public array $sources;

    public ?CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(int $id)
    {
        // Catatan pemeriksa, ringkasan bebas, fingerprint dan JSON bukti tidak diperlukan.
        $alert = DB::table('fraud_alerts')->where('id', $id)->first([
            'id', 'rule', 'state', 'subject_type', 'subject_id', 'user_id', 'ip', 'last_seen_at',
        ]);
        abort_unless($alert && $alert->subject_id > 0, 404);
        [$type, $sources, $minutes] = match ($alert->rule) {
            'login', 'admin', 'bot' => ['security', ['security'], 5],
            'callback' => ['security', ['callbacks'], 5],
            'api' => ['api', ['api'], 5],
            'velocity' => ['transaction', ['orders'], 5],
            'destination' => ['transaction', ['orders'], 15],
            'conflict' => ['transaction', ['audit'], 1440],
            'deposit' => ['deposit', ['deposits'], null],
            'refund' => ['transaction', ['orders', 'wallet'], null],
            'wallet' => ['member', ['wallet'], null],
            default => abort(404),
        };
        abort_unless($alert->subject_type === $type, 404);
        if (in_array($type, ['security', 'api'], true)) {
            abort_unless(filter_var($alert->ip, FILTER_VALIDATE_IP), 404);
        } else {
            $alert->ip = null;
        }
        if (in_array($alert->rule, ['velocity', 'deposit', 'refund', 'wallet'], true)) {
            abort_unless($alert->user_id > 0, 404);
        }
        abort_if($type === 'member' && $alert->subject_id !== $alert->user_id, 404);

        $this->alert = $alert;
        $this->sources = $sources;
        $this->end = CarbonImmutable::parse($alert->last_seen_at, 'UTC')->timezone('Asia/Jakarta');
        $this->start = $minutes ? $this->end->subMinutes($minutes) : null;
    }

    /** Filter yang ditampilkan di tautan juga dipasang ulang dari kasus saat log dibaca. */
    public function filters(string $source): array
    {
        abort_unless(in_array($source, $this->sources, true), 404);

        return array_filter([
            'source' => $source, 'case' => $this->alert->id, 'subject_id' => $this->alert->subject_id,
            'ip' => $this->alert->ip, 'user_id' => $this->alert->user_id,
            'from' => $this->start?->toDateString(), 'until' => $this->start ? $this->end->toDateString() : null,
            'http' => $source === 'callbacks' ? 403 : null,
            'id' => in_array($source, ['deposits', 'orders'], true) && ! $this->start ? $this->alert->subject_id : null,
        ]);
    }

    public function constrain(Builder $query, string $source): void
    {
        if ($this->start) {
            $query->whereBetween('created_at', [$this->start->utc(), $this->end->utc()]);
            // Untuk kelompok kejadian, pemindai menyimpan MAX(id). Jangan ikutkan
            // kejadian baru pada detik yang sama. Subjek audit adalah ID transaksi.
            if ($source !== 'audit') {
                $query->where('id', '<=', $this->alert->subject_id);
            }
        }
        if ($source === 'orders') {
            $query->where('mode', 'production')->where('environment', TradingMode::current());
        }
        match ($this->alert->rule) {
            'login' => $query->where('event', 'login.failed'),
            'admin' => $query->where('event', 'admin.denied'),
            'bot' => $query->where('event', 'bot.blocked'),
            'api' => $query->whereIn('status_code', [401, 403]),
            'deposit' => $query->where('environment', TradingMode::current()),
            'conflict' => $query->where('action', 'transaction.conflict')->where('subject_type', 'transaction')
                ->where('subject_id', $this->alert->subject_id),
            'refund' => $query->when($source === 'wallet', fn ($q) => $q
                ->where('reference_type', 'transaction')->where('reference_id', $this->alert->subject_id)),
            'destination' => $this->sameDestination($query),
            default => null,
        };
    }

    private function sameDestination(Builder $query): void
    {
        // Bandingkan di basis data tanpa memuat tujuan atau zona ke aplikasi, tampilan atau URL.
        $query->whereExists(fn (Builder $q) => $q->from('transactions as anchor')->selectRaw('1')
            ->where('anchor.id', $this->alert->subject_id)
            ->whereColumn('anchor.mode', 'transactions.mode')->whereColumn('anchor.environment', 'transactions.environment')
            ->whereColumn('anchor.sku', 'transactions.sku')->whereColumn('anchor.destination', 'transactions.destination')
            ->where(fn ($zone) => $zone->whereColumn('anchor.zone', 'transactions.zone')
                ->orWhere(fn ($both) => $both->whereNull('anchor.zone')->whereNull('transactions.zone'))));
    }
}
