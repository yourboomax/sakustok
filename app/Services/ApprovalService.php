<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Deposits\BinanceReview;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\DigiflazzSendLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Kontrol dua orang (maker-checker) untuk tindakan finansial dan bukti sensitif.
 *
 * Pengajuan tidak pernah mengubah saldo, status pesanan atau SN. Perubahan hanya terjadi saat
 * admin kedua yang berbeda menyetujui, di dalam satu transaksi basis data bersama auditnya.
 * Pengajuan dan keputusan ditandatangani HMAC, tidak dapat diubah, dan memerlukan kode 2FA yang
 * belum pernah dipakai.
 *
 * Urutan kunci, sama untuk seluruh jalur:
 *   1. kunci sesi pesanan (GET_LOCK), untuk bukti alternatif dan rekonsiliasi biaya, seperti callback
 *   2. akun admin menurut ID menaik (pelaksana eksklusif, pengaju bersama)
 *   3. baris persetujuan yang sudah ada (hanya keputusan)
 *   4. target: pesanan, member, deposit atau alert
 *   5. saldo dan mutasi
 * propose() tidak pernah mengunci baris persetujuan yang sudah ada, jadi tidak ada pasangan
 * target -> persetujuan yang berlawanan dengan decide(). Pembacaan tanpa kunci di dalam transaksi
 * hanya terjadi sesudah langkah 4, sehingga snapshot REPEATABLE READ tidak pernah lebih lama dari
 * target yang diputuskan.
 */
class ApprovalService
{
    public const EXCESS = 'transaction.reconcile_excess_cost';

    public const TYPES = [
        self::EXCESS => 'Rekonsiliasi biaya melebihi batas',
        'transaction.evidence' => 'Bukti alternatif pemasok',
        'transaction.release_sn' => 'Lepas SN asli pemasok ke member',
        'transaction.refund' => 'Refund manual',
        'transaction.resolve' => 'Tutup tinjauan transaksi',
        'balance.adjust' => 'Koreksi saldo',
        'deposit.resolve' => 'Tutup tinjauan deposit',
        BinanceReview::ACTION => 'Verifikasi deposit Binance Pay',
        'fraud.close' => 'Tutup alert finansial',
    ];

    // Sumber resmi yang dapat diperiksa ulang. Isinya tetap transkripsi admin, bukan data bertanda tangan pemasok.
    public const EVIDENCE_SOURCES = ['provider_dashboard' => 'Riwayat transaksi di dashboard pemasok', 'support_ticket' => 'Tiket atau jawaban tertulis kanal resmi pemasok'];

    public const TTL_HOURS = 24;

    public function __construct(private TransactionProcessor $processor, private WalletService $wallet, private TwoFactorGate $twoFactor) {}

    /**
     * @return int ID persetujuan. Kiriman ulang dengan request_id dan isi sama mengembalikan ID yang sama.
     */
    public function propose(User $maker, string $type, int $targetId, array $input, string $reason, string $requestId, ?string $otp = null): int
    {
        if (! isset(self::TYPES[$type]) || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
            throw new H2hException('23', 'Jenis persetujuan atau alasan tidak valid.', 422);
        }
        $artifact = $type === 'transaction.evidence' ? EvidenceArtifact::validate($input) : null;
        // Masukan dibandingkan apa adanya, bukan dihitung ulang dari keadaan target yang bisa sudah berubah.
        $original = [
            'maker' => $maker->id, 'type' => $type, 'target' => $targetId, 'reason' => $reason,
            'input' => $artifact ? array_diff_key($artifact, ['content' => 1]) + ['statement' => $input['statement'] ?? null] : $input,
        ];
        $inputMac = IntegrityKey::mac('approval.input', $original);
        if (($id = $this->replayedProposal($requestId, $original)) !== null) {
            return $id;
        }

        try {
            return $this->twoFactor->transaction($maker->id, 'proposal', function () use ($maker, $type, $targetId, $input, $reason, $requestId, $otp, $artifact, $inputMac) {
                $maker = $this->lockAdmin($maker->id, exclusive: true);
                $this->twoFactor->consume($maker->id, $otp);
                [$targetType, $payload] = $this->prepare($type, $targetId, $input);
                if (DB::table('approval_requests')->where('target_type', $targetType)->where('target_id', $targetId)
                    ->where('action_type', $type)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
                    throw new H2hException('24', 'Masih ada pengajuan yang menunggu persetujuan untuk target ini.', 409);
                }
                if ($artifact) {
                    $payload['artifact'] = EvidenceArtifact::store($artifact, $targetId, $payload['attempt_id'], $requestId, $maker->id);
                }
                $now = now();
                $row = [
                    'request_id' => $requestId, 'action_type' => $type, 'target_type' => $targetType, 'target_id' => $targetId,
                    'payload_hash' => IntegrityKey::mac('approval.payload', $payload),
                    'evidence_hash' => $artifact['sha256'] ?? $payload['evidence_hash'] ?? $payload['sn_hash'] ?? null, 'reason' => $reason, 'maker_id' => $maker->id,
                    'expires_at' => $now->copy()->addHours(self::TTL_HOURS)->format('Y-m-d H:i:s'),
                    'created_at' => $now->format('Y-m-d H:i:s'), 'input_mac' => $inputMac,
                ];
                $id = DB::table('approval_requests')->insertGetId($row + [
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'status' => 'pending', 'updated_at' => $row['created_at'],
                    'request_mac' => IntegrityKey::mac('approval.request', ApprovalGrant::requestFields((object) $row)),
                ]);
                AdminNotifications::publish('approval.new', $id);
                AdminAudit::record($maker, 'approval.proposed', 'approval', $id, [], [
                    'type' => $type, 'target' => [$targetType, $targetId], 'payload_hash' => $row['payload_hash'],
                    'evidence_hash' => $row['evidence_hash'], 'reason' => $reason,
                ], $requestId);

                return $id;
            });
        } catch (H2hException|UniqueConstraintViolationException $error) {
            // Kiriman ulang yang berjalan bersamaan: pengajuan pertama sudah dikomit saat kita menunggu.
            if (($id = $this->replayedProposal($requestId, $original)) !== null) {
                return $id;
            }
            throw $error instanceof H2hException ? $error : new H2hException('24', 'ID permintaan sudah dipakai. Muat ulang halaman.', 409);
        }
    }

    private function replayedProposal(string $requestId, array $original): ?int
    {
        $row = DB::table('approval_requests')->useWritePdo()->where('request_id', $requestId)->first();
        if ($row && (ApprovalGrant::payload($row) === null || ! IntegrityKey::verify('approval.input', $original, $row->input_mac))) {
            throw new H2hException('24', 'ID permintaan sudah dipakai untuk pengajuan lain.', 409);
        }

        return $row ? (int) $row->id : null;
    }

    /**
     * @param  array  $check  hasil pemeriksaan sumber oleh pemeriksa, wajib untuk bukti alternatif
     * @return string status pengajuan yang tersimpan
     */
    public function approve(User $checker, int $approvalId, string $decisionRequestId, string $reason, ?string $otp = null, array $check = []): string
    {
        return $this->decide($checker, $approvalId, $decisionRequestId, $reason, $otp, 'approved', $check);
    }

    public function reject(User $checker, int $approvalId, string $decisionRequestId, string $reason, ?string $otp = null, array $check = []): string
    {
        return $this->decide($checker, $approvalId, $decisionRequestId, $reason, $otp, 'rejected', $check);
    }

    private function decide(User $checker, int $approvalId, string $decisionId, string $reason, ?string $otp, string $decision, array $check): string
    {
        if (mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
            throw new H2hException('23', 'Alasan keputusan wajib 5 sampai 200 karakter.', 422);
        }
        $submittedCheck = $check;
        $check = array_filter(array_intersect_key($check, array_flip(['method', 'reference', 'ref_id', 'customer_no', 'status'])), 'is_string');
        // Pembacaan awal di luar transaksi, hanya untuk urutan kunci dan kiriman ulang.
        $request = DB::table('approval_requests')->useWritePdo()->where('id', $approvalId)->first();
        if (! $request) {
            throw new H2hException('22', 'Pengajuan tidak ditemukan.', 404);
        }
        if ($request->action_type === BinanceReview::ACTION) {
            // Jangan simpan nomor penerimaan asli di log keputusan.
            $check = $decision === 'approved' && filled($check['reference'] ?? null)
                ? ['receipt' => BinanceReview::digest($check['reference'])] : [];
        }
        if ($request->action_type === self::EXCESS && $submittedCheck !== []) {
            throw new H2hException('23', 'Keputusan tidak menerima perubahan bukti atau biaya.', 422);
        }
        if ($this->replayedDecision($checker->id, $approvalId, $decisionId, $reason, $decision, $check)) {
            return $decision;
        }
        $status = null;
        $work = function () use ($checker, $request, $decisionId, $reason, $otp, $decision, $check, &$status) {
            $status = $this->decideLocked($checker, $request, $decisionId, $reason, $otp, $decision, $check);
        };
        try {
            $this->twoFactor->guard($checker->id, 'decision', fn () => in_array($request->action_type, ['transaction.evidence', self::EXCESS], true)
                // Bukti alternatif memakai kunci sesi yang sama dengan pengirim dan callback.
                ? (new DigiflazzSendLock)->callback((int) $request->target_id, $work)
                : DB::transaction($work, 3));
        } catch (H2hException|UniqueConstraintViolationException $error) {
            if ($this->replayedDecision($checker->id, $approvalId, $decisionId, $reason, $decision, $check)) {
                return $decision;
            }
            throw $error instanceof H2hException ? $error : new H2hException('24', 'ID keputusan sudah dipakai.', 409);
        }
        if ($status === 'expired') {
            throw new H2hException('24', 'Pengajuan sudah kedaluwarsa dan tidak dijalankan. Ajukan ulang.', 409);
        }

        return $status;
    }

    /**
     * Benar bila keputusan identik sudah tersimpan. ID keputusan yang sama untuk pengajuan, pemeriksa,
     * keputusan, alasan atau hasil pemeriksaan berbeda selalu ditolak.
     */
    private function replayedDecision(int $checkerId, int $approvalId, string $decisionId, string $reason, string $decision, array $check): bool
    {
        $row = DB::table('approval_requests')->useWritePdo()->where('decision_request_id', $decisionId)->first();
        if (! $row) {
            return false;
        }
        $stored = $row->decision_check === null ? [] : json_decode($row->decision_check, true);
        if ((int) $row->id !== $approvalId || (int) $row->approver_id !== $checkerId || $row->status !== $decision || $row->decision_reason !== $reason
            || ApprovalGrant::payload($row) === null || ! is_array($stored) || IntegrityKey::encode($stored) !== IntegrityKey::encode($check) || ! IntegrityKey::verify('approval.decision', ApprovalGrant::decisionFields($row), $row->decision_mac)) {
            throw new H2hException('24', 'ID keputusan sudah dipakai untuk keputusan berbeda. Tidak ada yang diubah.', 409);
        }

        return true;
    }

    private function decideLocked(User $checker, object $request, string $decisionId, string $reason, ?string $otp, string $decision, array $check): string
    {
        $approve = $decision === 'approved';
        $makerId = (int) $request->maker_id;
        if ($makerId === $checker->id) {
            throw new H2hException('13', 'Pemeriksa harus admin yang berbeda dari pengaju.', 403);
        }
        $admins = [];
        foreach ($makerId < $checker->id ? [$makerId, $checker->id] : [$checker->id, $makerId] as $id) {
            try {
                $admins[$id] = $this->lockAdmin($id, $id === $makerId ? 'Pengaju sudah tidak aktif sebagai admin. Ajukan ulang.' : null, $id === $checker->id);
            } catch (H2hException $error) {
                // Pengajuan dari admin yang sudah tidak aktif tetap boleh ditolak, tidak boleh disetujui.
                if ($id === $checker->id || $approve) {
                    throw $error;
                }
            }
        }
        $checker = $admins[$checker->id];
        $this->twoFactor->consume($checker->id, $otp);

        $request = DB::table('approval_requests')->where('id', $request->id)->lockForUpdate()->first();
        $target = $this->lockTarget($request->target_type, (int) $request->target_id);
        // Mulai titik ini pembacaan tanpa kunci aman: snapshot dibuat sesudah target dikunci.
        $now = now();
        if ($request->status === 'expired' || ($request->status === 'pending' && $now->gte($request->expires_at))) {
            $this->expire($checker, $request, $decisionId, $decision);

            return 'expired';
        }
        if ($request->status !== 'pending') {
            throw new H2hException('24', 'Pengajuan sudah diputuskan.', 409);
        }
        if ((int) $request->maker_id !== $makerId || ($payload = ApprovalGrant::payload($request)) === null) {
            throw new H2hException('24', 'Isi pengajuan tidak lolos pemeriksaan integritas. Tidak ada yang dijalankan.', 409);
        }
        if ($approve && $request->action_type === 'transaction.evidence') {
            $this->ensureIndependentCheck($checker, $payload, $check);
        }
        $time = $now->format('Y-m-d H:i:s');
        $values = [
            'status' => $decision, 'approver_id' => $checker->id, 'decision_request_id' => $decisionId, 'decision_reason' => $reason,
            'decision_check' => $check ? json_encode($check, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'approved_at' => $approve ? $time : null, 'decided_at' => $time,
        ];
        $decided = (object) ($values + (array) $request);
        foreach ($values as $name => $value) {
            $decided->{$name} = $value;
        }
        DB::table('approval_requests')->where('id', $request->id)->update($values + [
            'decision_mac' => IntegrityKey::mac('approval.decision', ApprovalGrant::decisionFields($decided)), 'updated_at' => $time,
        ]);
        $result = $approve ? $this->execute($request, $payload, $target, $admins[$makerId], $checker, $check) : [];
        AdminAudit::record($checker, 'approval.'.$decision, 'approval', (int) $request->id, ['status' => 'pending'], [
            'status' => $decision, 'type' => $request->action_type, 'target' => [$request->target_type, (int) $request->target_id],
            'maker_id' => $makerId, 'checker_id' => $checker->id, 'payload_hash' => $request->payload_hash,
            'evidence_hash' => $request->evidence_hash, 'reason' => $reason, ...($check ? ['check' => $check] : []), ...$result,
        ], $decisionId);

        return $decision;
    }

    /** Keputusan terlambat tidak pernah menjadi approved atau rejected. Setiap percobaan diaudit. */
    private function expire(User $checker, object $request, string $decisionId, string $attempted): void
    {
        if ($request->status === 'pending') {
            $time = now()->format('Y-m-d H:i:s');
            DB::table('approval_requests')->where('id', $request->id)->update(['status' => 'expired', 'decided_at' => $time, 'updated_at' => $time]);
        } elseif (DB::table('audit_logs')->where('request_id', $decisionId)->exists()) {
            return; // Kiriman ulang percobaan terlambat yang sudah dicatat.
        }
        AdminAudit::record($checker, $request->status === 'pending' ? 'approval.expired' : 'approval.late_attempt', 'approval', (int) $request->id,
            ['status' => $request->status], ['status' => 'expired', 'attempted' => $attempted], $decisionId);
    }

    /**
     * Pemeriksa membuka artefak, memeriksa sendiri ke sumber resmi, lalu mengetik ulang nilai kritis
     * tanpa melihat isian pengaju. Nilai yang berbeda menolak persetujuan.
     */
    private function ensureIndependentCheck(User $checker, array $payload, array $check): void
    {
        $statement = $payload['statement'];
        if (! isset(self::EVIDENCE_SOURCES[$check['method'] ?? '']) || mb_strlen(trim($check['reference'] ?? '')) < 3 || mb_strlen($check['reference']) > 100) {
            throw new H2hException('23', 'Isi cara dan referensi pemeriksaan Anda ke sumber resmi pemasok.', 422);
        }
        if (! EvidenceArtifact::viewedBy($payload['artifact']['id'], $checker->id)) {
            throw new H2hException('22', 'Buka artefak bukti sebelum memutuskan.');
        }
        foreach (['ref_id', 'customer_no', 'status'] as $field) {
            if (($check[$field] ?? null) !== $statement[$field]) {
                throw new H2hException('22', 'Hasil pemeriksaan Anda berbeda dari pengajuan. Transaksi tetap pending.');
            }
        }
    }

    private function lockTarget(string $type, int $id): ?object
    {
        return match ($type) {
            'transaction' => Transaction::lockForUpdate()->find($id),
            'user' => User::where('role', 'member')->lockForUpdate()->find($id),
            'deposit' => Deposit::lockForUpdate()->find($id),
            'fraud_alert' => DB::table('fraud_alerts')->where('id', $id)->lockForUpdate()->first(),
            default => null,
        };
    }

    /** @return array{0: string, 1: array} jenis target dan payload. Target dikunci sebelum dibaca. */
    private function prepare(string $type, int $targetId, array $input): array
    {
        if ($type === 'balance.adjust') {
            $member = $this->lockTarget('user', $targetId);
            $amount = $input['amount'] ?? null;
            if (! $member || ! is_int($amount) || $amount === 0 || abs($amount) > 1_000_000_000) {
                throw new H2hException('23', 'Member atau nominal koreksi tidak valid.', 422);
            }

            return ['user', ['member_id' => $member->id, 'amount' => $amount]];
        }
        if ($type === 'fraud.close') {
            $alert = $this->lockTarget('fraud_alert', $targetId);
            if (! $alert || ! in_array($alert->rule, FraudMonitor::FINANCIAL, true)
                || ! in_array($input['state'] ?? null, FraudMonitor::CLOSED, true)
                || ! is_string($input['note'] ?? null) || ! hash_equals(FraudMonitor::version($alert), (string) ($input['version'] ?? ''))) {
                throw new H2hException('24', 'Alert berubah atau tidak memerlukan persetujuan. Muat ulang.', 409);
            }

            return ['fraud_alert', ['alert_id' => $alert->id, 'state' => $input['state'], 'note' => $input['note'], 'version' => $input['version']]];
        }
        if ($type === BinanceReview::ACTION) {
            return ['deposit', BinanceReview::propose($this->lockTarget('deposit', $targetId), $input)];
        }
        if ($type === 'deposit.resolve') {
            $deposit = $this->lockTarget('deposit', $targetId);
            if (! $deposit) {
                throw new H2hException('22', 'Deposit tidak ditemukan.', 404);
            }
            if (! $deposit->needs_review || $deposit->status === 'unpaid') {
                throw new H2hException('22', 'Tunggu status akhir tagihan. Hanya deposit yang ditandai tinjauan dapat ditutup.');
            }

            return ['deposit', ['status' => $deposit->status, 'amount' => (int) $deposit->amount]];
        }

        $order = $this->lockTarget('transaction', $targetId);
        if (! $order) {
            throw new H2hException('22', 'Transaksi tidak ditemukan.', 404);
        }
        $payload = match ($type) {
            self::EXCESS => array_keys($input) === ['note'] && is_string($input['note']) && mb_strlen(trim($input['note'])) >= 5 && mb_strlen($input['note']) <= 200
                ? $this->processor->excessCost($order, $input['note']) : null,
            'transaction.evidence' => $this->processor->alternativeEvidence($order, $input),
            'transaction.release_sn' => $this->processor->heldSerial($order),
            'transaction.refund' => $this->processor->refundable($order) ? ['price' => $order->price] : null,
            'transaction.resolve' => $this->resolvable($order) ? ['status' => $order->status] : null,
        };
        if ($payload === null) {
            throw new H2hException('22', 'Kondisi transaksi tidak memenuhi syarat tindakan ini.');
        }

        return ['transaction', $payload];
    }

    /** Dua admin tidak boleh menutup konflik bukti pemasok, atau pesanan gagal yang dananya belum kembali. */
    private function resolvable(Transaction $order): bool
    {
        return $order->status !== 'pending' && $order->needs_review && $order->send_token === null && ! AttemptEvidence::hasConflict($order)
            && ($order->status !== 'failed' || $order->mode !== 'production' || AttemptEvidence::refunded($order));
    }

    /** Dijalankan di dalam transaksi keputusan. Setiap jalur memakai persetujuan tepat satu kali. */
    private function execute(object $request, array $payload, ?object $target, User $maker, User $checker, array $check): array
    {
        $approvalId = (int) $request->id;
        if ($target === null) {
            throw new H2hException('22', 'Target pengajuan tidak ditemukan.', 404);
        }
        if ($request->action_type === BinanceReview::ACTION) {
            BinanceReview::settle($target, $approvalId, $checker, $check);

            return ['target_status' => $target->status];
        }
        if ($request->action_type === 'balance.adjust') {
            $this->wallet->adjust($checker, $target, $payload['amount'], $request->reason, $request->request_id, $approvalId);

            return [];
        }
        if ($request->action_type === 'transaction.refund') {
            $this->wallet->refund($target, $approvalId);

            return ['order_status' => $target->status];
        }

        if (in_array($request->action_type, ['transaction.resolve', 'deposit.resolve'], true)) {
            ApprovalGrant::consume($approvalId, $request->action_type, (int) $request->target_id, $checker->id);
        }
        if ($request->action_type === 'fraud.close') {
            app(FraudMonitor::class)->closeApproved($checker, $target->id, $approvalId);

            return [];
        }
        $done = match ($request->action_type) {
            self::EXCESS => $this->processor->reconcileExcessCost($target, $checker, $approvalId),
            'transaction.evidence' => $this->processor->applyAlternativeEvidence($target, $checker->id, $approvalId),
            'transaction.release_sn' => $this->processor->releaseSerial($target, $approvalId, $checker->id),
            'transaction.resolve' => $target->status === $payload['status'] && $this->resolvable($target) && $target->update(['needs_review' => false]),
            'deposit.resolve' => $target->status === $payload['status'] && $target->needs_review && $target->update(['needs_review' => false]),
        };
        if (! $done) {
            throw new H2hException('22', 'Kondisi target berubah sejak pengajuan. Pengajuan tidak dijalankan.');
        }

        return ['target_status' => $target->refresh()->status];
    }

    private function lockAdmin(int $id, ?string $message = null, bool $exclusive = false): User
    {
        $user = ActiveAccount::lock($id, $exclusive);
        if (! $user->isAdmin()) {
            throw new H2hException('13', $message ?? 'Tindakan ini memerlukan admin aktif.', 403);
        }

        return $user;
    }
}
