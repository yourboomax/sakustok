<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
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
            // Kewenangan dibaca ulang setelah kunci pemindaian diperoleh, sebelum sinyal ditulis.
            if ($actor) {
                abort_unless(DB::transaction(fn () => ActiveAccount::lock($actor->id)->isAdmin()), 403);
            }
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
                $signals = [];
                foreach ($query->selectRaw('ip, COUNT(*) AS hits, MAX(id) AS last_id')->groupBy('ip')->havingRaw('COUNT(*) >= ?', [$limit])->get() as $row) {
                    $signals[$row->ip] = [
                        'subject_id' => (int) $row->last_id, 'summary' => $row->hits.' kejadian dalam 5 menit',
                        'evidence' => ['jumlah' => $row->hits, 'menit' => 5],
                        'subject_type' => $rule === 'api' ? 'api' : 'security', 'user_id' => null, 'ip' => $row->ip,
                    ];
                }
                $found += $this->signalMany($actor, $rule, $signals);
            }

            $orders = DB::table('transactions')->where('mode', 'production')->where('environment', TradingMode::current());
            $bursts = (clone $orders)->where('created_at', '>=', $since)->groupBy('user_id')
                ->selectRaw('user_id, COUNT(*) AS hits, MAX(id) AS last_id')->havingRaw('COUNT(*) >= 10')->get();
            $signals = [];
            foreach ($bursts as $row) {
                $signals[(string) $row->user_id] = [
                    'subject_id' => (int) $row->last_id, 'summary' => $row->hits.' pesanan dalam 5 menit',
                    'evidence' => ['pesanan' => $row->hits, 'menit' => 5], 'subject_type' => 'transaction',
                    'user_id' => (int) $row->user_id, 'ip' => null,
                ];
            }
            $found += $this->signalMany($actor, 'velocity', $signals);
            $shared = (clone $orders)->where('created_at', '>=', $now->copy()->subMinutes(15))->groupBy('sku', 'destination', 'zone')
                ->selectRaw('sku, destination, zone, COUNT(DISTINCT user_id) AS members, MAX(id) AS last_id')
                ->havingRaw('COUNT(DISTINCT user_id) >= 3')->get();
            $signals = [];
            foreach ($shared as $row) {
                $scope = hash_hmac('sha256', json_encode([$row->sku, $row->destination, $row->zone]), config('app.key'));
                $signals[$scope] = [
                    'subject_id' => (int) $row->last_id, 'summary' => $row->members.' akun untuk satu tujuan',
                    'evidence' => ['sku' => $row->sku, 'akun' => $row->members, 'menit' => 15, 'akhir_tujuan' => '***'.substr($row->destination, -2)],
                    'subject_type' => 'transaction', 'user_id' => null, 'ip' => null,
                ];
            }
            $found += $this->signalMany($actor, 'destination', $signals);
            $missingRefunds = (clone $orders)->where(fn ($q) => $q->where('status', 'failed')->orWhere('refunded_amount', '>', 0))
                ->whereExists(fn ($q) => $q->from('balance_mutations as debit')->where('debit.reference_type', 'transaction')
                    ->where('debit.type', 'purchase')->whereColumn('debit.reference_id', 'transactions.id')
                    ->whereColumn('debit.user_id', 'transactions.user_id')->where('debit.amount', '<', 0))
                ->whereNotExists(fn ($q) => $q->from('balance_mutations as credit')->where('credit.reference_type', 'transaction')
                    ->whereColumn('credit.reference_id', 'transactions.id')->whereColumn('credit.user_id', 'transactions.user_id')
                    ->whereRaw("credit.type = CASE WHEN transactions.status = 'failed' THEN 'refund' ELSE 'partial_refund' END")
                    ->whereRaw("credit.amount = CASE WHEN transactions.status = 'failed' THEN transactions.price ELSE transactions.refunded_amount END"));
            foreach ($this->batched($missingRefunds->selectRaw("id, CASE WHEN status = 'failed' THEN price ELSE refunded_amount END AS price, user_id")) as $rows) {
                $found += $this->signalMany($actor, 'refund', $rows->mapWithKeys(fn ($row) => [(string) $row->id => [
                    'subject_id' => (int) $row->id, 'summary' => 'Periksa refund transaksi #'.$row->id,
                    'evidence' => ['rupiah' => (int) $row->price], 'subject_type' => 'transaction',
                    'user_id' => (int) $row->user_id, 'ip' => null,
                ]])->all());
            }
            $deposits = DB::table('deposits')->where('needs_review', true)->where('environment', TradingMode::current());
            foreach ($this->batched($deposits->select('id', 'user_id', 'status', 'amount', 'updated_at')) as $rows) {
                $found += $this->signalMany($actor, 'deposit', $rows->mapWithKeys(fn ($row) => [(string) $row->id => [
                    'subject_id' => (int) $row->id, 'summary' => 'Periksa pembayaran #'.$row->id,
                    'evidence' => ['status' => $row->status, 'rupiah' => $row->amount, 'versi' => $row->updated_at],
                    'subject_type' => 'deposit', 'user_id' => (int) $row->user_id, 'ip' => null,
                ]])->all());
            }
            $conflicts = DB::table('audit_logs')->where('action', 'transaction.conflict')->where('created_at', '>=', $now->copy()->subDay())
                ->selectRaw('subject_id, MAX(id) AS last_id, COUNT(*) AS hits')->groupBy('subject_id')->get();
            $found += $this->signalMany($actor, 'conflict', $conflicts->mapWithKeys(fn ($row) => [(string) $row->subject_id => [
                'subject_id' => (int) $row->subject_id, 'summary' => 'Konflik status transaksi #'.$row->subject_id,
                'evidence' => ['jumlah' => $row->hits, 'audit' => $row->last_id], 'subject_type' => 'transaction',
                'user_id' => null, 'ip' => null,
            ]])->all());
            foreach ($this->batched($this->reconciliation->discrepancies(), 200, 'u.id') as $rows) {
                $found += $this->signalMany($actor, 'wallet', $rows->mapWithKeys(fn ($row) => [(string) $row->id => [
                    'subject_id' => (int) $row->id, 'summary' => 'Selisih saldo akun #'.$row->id,
                    'evidence' => ['saldo' => (int) $row->balance, 'mutasi' => (int) $row->ledger, 'selisih' => (int) $row->balance - (int) $row->ledger],
                    'subject_type' => 'member', 'user_id' => (int) $row->id, 'ip' => null,
                ]])->all());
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

    /**
     * Pecah hasil query panjang menjadi potongan pendek agar satu pemindaian tidak memegang ribuan baris sekaligus.
     */
    private function batched(Builder|\Illuminate\Database\Eloquent\Builder $query, int $size = 500, string $column = 'id'): \Generator
    {
        $last = 0;
        do {
            $rows = (clone $query)->where($column, '>', $last)->orderBy($column)->limit($size)->get();
            if ($rows->isNotEmpty()) {
                $last = $rows->last()->id;
                yield $rows;
            }
        } while ($rows->count() === $size);
    }

    /**
     * Simpan banyak sinyal untuk satu aturan dalam potongan tetap, tanpa transaksi per sinyal.
     *
     * @param  array<string, array{subject_id:int, summary:string, evidence:array, subject_type:string, user_id:?int, ip:?string}>  $signals
     */
    private function signalMany(?User $actor, string $rule, array $signals): int
    {
        if (! $signals) {
            return 0;
        }
        $fingerprints = [];
        foreach (array_keys($signals) as $scope) {
            $fingerprints[hash('sha256', $rule.':'.$scope)] = $signals[$scope];
        }
        foreach (array_chunk($fingerprints, 100, true) as $batch) {
            DB::transaction(fn () => $this->storeSignals($actor, $rule, $batch), 3);
        }

        // Hitungan tetap jumlah sinyal yang terdeteksi (perilaku lama), walau hanya $changed yang ditulis.
        return count($signals);
    }

    /**
     * Satu potongan maksimal 100 alert: baca, tulis dan audit dalam satu transaksi. Alert dikunci saat
     * dibaca, sehingga keputusan pemeriksa yang berjalan bersamaan tidak tertimpa. Bila akses pelaksana
     * dicabut di tengah pemindaian, potongan berikutnya batal dan yang sudah tersimpan tetap teraudit.
     */
    private function storeSignals(?User $actor, string $rule, array $batch): void
    {
        if ($actor) {
            AdminAudit::authorize($actor);
        }
        $now = now();
        $existing = DB::table('fraud_alerts')->whereIn('fingerprint', array_keys($batch))->orderBy('id')->lockForUpdate()
            ->get(['fingerprint', 'subject_id', 'evidence', 'state', 'reviewer_id', 'note', 'created_at'])->keyBy('fingerprint');
        // Upsert menyusun daftar kolom dari baris pertama, jadi setiap baris dalam satu batch wajib punya kunci yang sama.
        $records = [];
        foreach ($batch as $fingerprint => $signal) {
            $evidence = json_encode($signal['evidence'], JSON_THROW_ON_ERROR);
            $old = $existing[$fingerprint] ?? null;
            $reopen = $old && in_array($old->state, ['resolved', 'dismissed'], true);
            if ($old) {
                // Pengulangan scheduler dan keluarnya kejadian lama dari jendela waktu bukan bukti baru.
                $oldEvidence = json_decode($old->evidence, true);
                $newEvidence = json_decode($evidence, true);
                $isNew = (int) $old->subject_id !== $signal['subject_id']
                    || ($rule === 'conflict' && $oldEvidence['audit'] !== $newEvidence['audit'])
                    || (in_array($rule, ['wallet', 'deposit', 'refund'], true) && $oldEvidence != $newEvidence);
                if (! $isNew) {
                    continue;
                }
            }
            $records[] = [
                'fingerprint' => $fingerprint, 'rule' => $rule, 'level' => self::RULES[$rule][0],
                'subject_type' => $signal['subject_type'], 'subject_id' => $signal['subject_id'],
                'user_id' => $signal['user_id'], 'ip' => $signal['ip'], 'summary' => $signal['summary'],
                'evidence' => $evidence, 'last_seen_at' => $now, 'updated_at' => $now,
                'state' => $reopen ? 'open' : ($old->state ?? 'open'),
                'reviewer_id' => $reopen ? null : ($old->reviewer_id ?? null),
                'note' => $reopen ? null : ($old->note ?? null),
                'created_at' => $old->created_at ?? $now,
            ];
        }
        if (! $records) {
            return;
        }
        DB::table('fraud_alerts')->upsert($records, ['fingerprint'],
            ['subject_id', 'summary', 'evidence', 'last_seen_at', 'updated_at', 'state', 'reviewer_id', 'note']);
        if ($actor) {
            AdminAudit::record($actor, 'monitor.scan_batch', 'monitor', 0, [], ['rule' => $rule, 'alerts' => count($records)]);
        }
    }

    // Alert finansial. Penutupan (selesai atau bukan fraud) memerlukan persetujuan dua admin.
    public const FINANCIAL = ['deposit', 'conflict', 'wallet', 'refund'];

    public const CLOSED = ['resolved', 'dismissed'];

    public function review(User $actor, int $id, array $input): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($actor, $id, $input) {
            // Status admin di sesi bisa tertinggal. Kunci akun pelaksana sebelum alert.
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $query = DB::table('fraud_alerts')->where('id', $id);
            $case = $query->lockForUpdate()->first();
            abort_unless($case, 404);
            if (! hash_equals(self::version($case), $input['version'])) {
                throw new H2hException('24', 'Bukti atau status berubah. Periksa ulang sebelum menyimpan.', 409);
            }
            if (in_array($case->rule, self::FINANCIAL, true) && in_array($input['state'], self::CLOSED, true)) {
                throw new H2hException('22', 'Penutupan alert finansial memerlukan persetujuan dua admin. Ajukan lewat persetujuan.');
            }
            $change = ['state' => $input['state'], 'note' => $input['note'], 'reviewer_id' => $actor->id];
            $query->update([...$change, 'updated_at' => now()]);
            AdminAudit::record($actor, 'fraud.reviewed', 'fraud_alert', $id,
                ['state' => $case->state, 'note' => $case->note, 'rule' => $case->rule, 'source' => $case->subject_id], $change);
        }, 3);
    }

    // Dijalankan ApprovalService di dalam transaksi persetujuan. $checker sudah dikunci dan aktif.
    public function closeApproved(User $checker, int $alertId, int $approvalId): void
    {
        $grant = ApprovalGrant::consume($approvalId, 'fraud.close', $alertId, $checker->id);
        $payload = $grant->data;
        $query = DB::table('fraud_alerts')->where('id', $payload['alert_id']);
        $case = $query->lockForUpdate()->first();
        if (! $case || ! hash_equals(self::version($case), $payload['version'])) {
            throw new H2hException('24', 'Alert berubah sejak pengajuan. Ajukan ulang.', 409);
        }
        $change = ['state' => $payload['state'], 'note' => $payload['note'], 'reviewer_id' => $checker->id];
        $query->update([...$change, 'updated_at' => now()]);
        AdminAudit::record($checker, 'fraud.reviewed', 'fraud_alert', (int) $case->id,
            ['state' => $case->state, 'note' => $case->note, 'rule' => $case->rule, 'source' => $case->subject_id],
            [...$change, 'maker_id' => (int) $grant->maker_id, 'approval_id' => $approvalId]);
    }

    public static function version(object $case): string
    {
        return hash('sha256', json_encode([$case->id, $case->state, $case->subject_id, $case->evidence, $case->note, $case->reviewer_id, $case->updated_at]));
    }
}
