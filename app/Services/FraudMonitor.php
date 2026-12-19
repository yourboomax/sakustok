<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class FraudMonitor
{
    public const RULES = [
        'login' => ['warning', 'Login ditolak', 'Minimal 5 login gagal dari satu IP dalam 5 menit.'],
        'api' => ['warning', 'Akses API ditolak', 'Minimal 10 respons 401 atau 403 dari satu IP dalam 5 menit.'],
        'callback' => ['critical', 'Callback tidak sah', 'Minimal 3 callback ditolak (403) dari satu IP dalam 5 menit.'],
        'admin' => ['critical', 'Akses admin ditolak', 'Minimal 3 penolakan akses admin dari satu IP dalam 5 menit.'],
        'bot' => ['warning', 'Bot formulir', 'Minimal 5 kiriman formulir yang tertahan pengaman bot dari satu IP dalam 5 menit.'],
        'velocity' => ['warning', 'Lonjakan pesanan', 'Minimal 10 pesanan berbeda per akun dalam 5 menit.'],
        'destination' => ['warning', 'Tujuan lintas akun', 'Minimal 3 akun memesan SKU yang sama ke tujuan dan zona yang sama dalam 15 menit.'],
        'deposit' => ['critical', 'Deposit perlu verifikasi', 'Pembayaran bertanda tinjauan, termasuk nominal tidak sesuai, konflik atau pembayaran terlambat.'],
        'conflict' => ['critical', 'Status pemasok bertentangan', 'Perubahan status yang ditolak oleh mesin transaksi dalam 24 jam.'],
        'wallet' => ['critical', 'Selisih saldo', 'Saldo tersimpan berbeda dari total mutasi akun.'],
        'refund' => ['critical', 'Refund tidak sesuai', 'Transaksi gagal yang sudah didebit tidak memiliki refund dengan nominal dan akun yang cocok.'],
    ];

    public function __construct(private AdminReconciliationService $reconciliation) {}

    public function scan(?User $actor = null): int
    {
        abort_if($actor && ! $actor->isAdmin(), 403);
        $lock = Cache::lock('monitor:scan', 180);
        if (! $lock->get()) {
            throw new H2hException('29', 'Pemindaian lain masih berjalan.', 409);
        }
        try {
            $now = now();
            $since = $now->copy()->subMinutes(5);
            $found = 0;
            $security = DB::table('security_events')->where('created_at', '>=', $since)->whereNotNull('ip');
            $sources = [
                'login' => [(clone $security)->where('event', 'login.failed'), 5],
                'admin' => [(clone $security)->where('event', 'admin.denied'), 3],
                'bot' => [(clone $security)->where('event', 'bot.blocked'), 5],
                'callback' => [(clone $security)->whereIn('event', ['callback.tripay', 'callback.digiflazz'])->where('http_status', 403), 3],
                'api' => [DB::table('api_logs')->where('created_at', '>=', $since)->whereNotNull('ip')->whereIn('status_code', [401, 403]), 10],
            ];
            foreach ($sources as $rule => [$query, $limit]) {
                foreach ($query->selectRaw('ip, COUNT(*) AS hits, MAX(id) AS last_id')->groupBy('ip')->havingRaw('COUNT(*) >= ?', [$limit])->get() as $row) {
                    $this->signal($rule, $row->ip, $rule === 'api' ? 'api' : 'security', $row->last_id,
                        $row->hits.' kejadian dalam 5 menit', ['jumlah' => $row->hits, 'menit' => 5],
                        ip: $row->ip);
                    $found++;
                }
            }

            $orders = DB::table('transactions')->where('mode', 'production')->where('environment', TradingMode::current());
            $bursts = (clone $orders)->where('created_at', '>=', $since)->groupBy('user_id')
                ->selectRaw('user_id, COUNT(*) AS hits, MAX(id) AS last_id')->havingRaw('COUNT(*) >= 10')->get();
            foreach ($bursts as $row) {
                $this->signal('velocity', (string) $row->user_id, 'transaction', $row->last_id,
                    $row->hits.' pesanan dalam 5 menit', ['pesanan' => $row->hits, 'menit' => 5], $row->user_id);
                $found++;
            }
            $shared = (clone $orders)->where('created_at', '>=', $now->copy()->subMinutes(15))->groupBy('sku', 'destination', 'zone')
                ->selectRaw('sku, destination, zone, COUNT(DISTINCT user_id) AS members, MAX(id) AS last_id')
                ->havingRaw('COUNT(DISTINCT user_id) >= 3')->get();
            foreach ($shared as $row) {
                $scope = hash_hmac('sha256', json_encode([$row->sku, $row->destination, $row->zone]), config('app.key'));
                $this->signal('destination', $scope, 'transaction', $row->last_id, $row->members.' akun untuk satu tujuan', [
                    'sku' => $row->sku, 'akun' => $row->members, 'menit' => 15, 'akhir_tujuan' => '***'.substr($row->destination, -2),
                ]);
                $found++;
            }
            $missingRefunds = (clone $orders)->where('status', 'failed')
                ->whereExists(fn ($q) => $q->from('balance_mutations as debit')->where('debit.reference_type', 'transaction')
                    ->where('debit.type', 'purchase')->whereColumn('debit.reference_id', 'transactions.id')
                    ->whereColumn('debit.user_id', 'transactions.user_id')->where('debit.amount', '<', 0))
                ->whereNotExists(fn ($q) => $q->from('balance_mutations as credit')->where('credit.reference_type', 'transaction')
                    ->where('credit.type', 'refund')->whereColumn('credit.reference_id', 'transactions.id')
                    ->whereColumn('credit.user_id', 'transactions.user_id')->whereColumn('credit.amount', 'transactions.price'));
            foreach ($missingRefunds->select('id', 'price', 'user_id')->lazyById() as $row) {
                $this->signal('refund', (string) $row->id, 'transaction', $row->id, 'Periksa refund transaksi #'.$row->id,
                    ['rupiah' => (int) $row->price], $row->user_id);
                $found++;
            }
            $deposits = DB::table('deposits')->where('needs_review', true)->where('environment', TradingMode::current());
            foreach ($deposits->select('id', 'user_id', 'status', 'amount', 'updated_at')->lazyById() as $row) {
                $this->signal('deposit', (string) $row->id, 'deposit', $row->id, 'Periksa pembayaran #'.$row->id,
                    ['status' => $row->status, 'rupiah' => $row->amount, 'versi' => $row->updated_at], $row->user_id);
                $found++;
            }
            $conflicts = DB::table('audit_logs')->where('action', 'transaction.conflict')->where('created_at', '>=', $now->copy()->subDay())
                ->selectRaw('subject_id, MAX(id) AS last_id, COUNT(*) AS hits')->groupBy('subject_id')->get();
            foreach ($conflicts as $row) {
                $this->signal('conflict', (string) $row->subject_id, 'transaction', $row->subject_id,
                    'Konflik status transaksi #'.$row->subject_id, ['jumlah' => $row->hits, 'audit' => $row->last_id]);
                $found++;
            }
            foreach ($this->reconciliation->discrepancies()->lazyById(200, 'u.id', 'id') as $row) {
                $this->signal('wallet', (string) $row->id, 'member', $row->id, 'Selisih saldo akun #'.$row->id,
                    ['saldo' => (int) $row->balance, 'mutasi' => (int) $row->ledger, 'selisih' => (int) $row->balance - (int) $row->ledger], $row->id);
                $found++;
            }
            DB::transaction(function () use ($actor, $found) {
                DB::table('settings')->updateOrInsert(['key' => 'monitor_last_scan'], ['value' => now()->toIso8601String()]);
                if ($actor) {
                    AdminAudit::record($actor, 'monitor.scan', 'monitor', 0, [], ['signals' => $found]);
                }
            });

            return $found;
        } finally {
            $lock->release();
        }
    }

    private function signal(string $rule, string $scope, string $type, int $id, string $summary, array $evidence, ?int $userId = null, ?string $ip = null): void
    {
        $fingerprint = hash('sha256', $rule.':'.$scope);
        $data = [
            'subject_id' => $id, 'summary' => $summary, 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'last_seen_at' => now(), 'updated_at' => now(),
        ];
        DB::transaction(function () use ($fingerprint, $rule, $type, $data, $userId, $ip) {
            $query = DB::table('fraud_alerts')->where('fingerprint', $fingerprint);
            $existing = $query->lockForUpdate()->first();
            if (! $existing) {
                DB::table('fraud_alerts')->insert([
                    ...$data, 'fingerprint' => $fingerprint, 'rule' => $rule, 'level' => self::RULES[$rule][0],
                    'subject_type' => $type, 'user_id' => $userId, 'ip' => $ip, 'created_at' => now(),
                ]);

                return;
            }
            // Pengulangan scheduler dan keluarnya kejadian lama dari jendela waktu bukan bukti baru.
            $oldEvidence = json_decode($existing->evidence, true);
            $newEvidence = json_decode($data['evidence'], true);
            $changed = (int) $existing->subject_id !== $data['subject_id']
                || ($rule === 'conflict' && $oldEvidence['audit'] !== $newEvidence['audit'])
                || (in_array($rule, ['wallet', 'deposit', 'refund'], true) && $oldEvidence != $newEvidence);
            if (! $changed) {
                return;
            }
            if (in_array($existing->state, ['resolved', 'dismissed'], true)) {
                $data += ['state' => 'open', 'reviewer_id' => null, 'note' => null];
            }
            $query->update($data);
        }, 3);
    }

    public function review(User $actor, int $id, array $input): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($actor, $id, $input) {
            $query = DB::table('fraud_alerts')->where('id', $id);
            $case = $query->lockForUpdate()->first();
            abort_unless($case, 404);
            if (! hash_equals(self::version($case), $input['version'])) {
                throw new H2hException('24', 'Bukti atau status berubah. Periksa ulang sebelum menyimpan.', 409);
            }
            $change = ['state' => $input['state'], 'note' => $input['note'], 'reviewer_id' => $actor->id];
            $query->update([...$change, 'updated_at' => now()]);
            AdminAudit::record($actor, 'fraud.reviewed', 'fraud_alert', $id,
                ['state' => $case->state, 'note' => $case->note, 'rule' => $case->rule, 'source' => $case->subject_id], $change);
        }, 3);
    }

    public static function version(object $case): string
    {
        return hash('sha256', json_encode([$case->id, $case->state, $case->subject_id, $case->evidence, $case->note, $case->reviewer_id, $case->updated_at]));
    }
}
