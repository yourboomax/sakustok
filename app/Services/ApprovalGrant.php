<?php

namespace App\Services;

use App\Models\Transaction;
use App\Services\Deposits\BinanceReview;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keaslian dan pemakaian satu kali persetujuan dua admin.
 *
 * Seluruh kolom pengajuan dan keputusan ditandatangani HMAC (kunci di luar basis data) dan
 * dicocokkan dengan audit pengajuan. Mengubah payload beserta hash-nya langsung di basis data
 * tidak menghasilkan persetujuan yang sah.
 */
final class ApprovalGrant
{
    /** Isi pengajuan yang ditandatangani saat diajukan. */
    public static function requestFields(object $row): array
    {
        return self::strings($row, ['request_id', 'action_type', 'target_type', 'target_id', 'payload_hash', 'evidence_hash',
            'reason', 'maker_id', 'expires_at', 'created_at', 'input_mac']);
    }

    public static function decisionFields(object $row): array
    {
        $check = $row->decision_check;

        return self::strings($row, ['request_mac', 'status', 'approver_id', 'decision_request_id', 'decision_reason', 'approved_at', 'decided_at'])
            + ['check' => is_string($check) ? json_decode($check, true) : $check];
    }

    /** Payload pengajuan bila seluruh tanda tangan dan audit pengajuan cocok, selain itu null. */
    public static function payload(object $row): ?array
    {
        $audit = DB::table('audit_logs')->useWritePdo()->where('request_id', $row->request_id)->first(['actor_id', 'action', 'subject_id', 'after']);

        return self::verifiedPayload($row, $audit);
    }

    private static function verifiedPayload(object $row, ?object $audit): ?array
    {
        $payload = json_decode($row->payload, true);
        if (! is_array($payload) || ! IntegrityKey::verify('approval.payload', $payload, $row->payload_hash)
            || ! IntegrityKey::verify('approval.request', self::requestFields($row), $row->request_mac)) {
            return null;
        }
        $after = $audit ? json_decode($audit->after, true) : null;

        return $audit && $audit->action === 'approval.proposed' && (int) $audit->subject_id === (int) $row->id
            && (int) $audit->actor_id === (int) $row->maker_id && is_array($after)
            && ($after['type'] ?? null) === $row->action_type && ($after['target'] ?? null) === [$row->target_type, (int) $row->target_id]
            && ($after['payload_hash'] ?? null) === $row->payload_hash
            && ($after['evidence_hash'] ?? null) === $row->evidence_hash ? $payload : null;
    }

    /**
     * Pakai persetujuan tepat satu kali, di dalam transaksi yang menjalankan tindakannya.
     * Baris persetujuan dikunci sebelum target.
     */
    public static function consume(?int $approvalId, string $type, int $targetId, ?int $checkerId = null): object
    {
        if (DB::transactionLevel() === 0) {
            throw new H2hException('13', 'Persetujuan wajib dipakai dalam transaksi.', 403);
        }
        $row = $approvalId === null ? null : DB::table('approval_requests')->where('id', $approvalId)->lockForUpdate()->first();
        if (! $row || ($payload = self::approved($row, $type, $targetId)) === null
            || ($checkerId !== null && (int) $row->approver_id !== $checkerId)) {
            throw new H2hException('13', 'Tindakan ini memerlukan persetujuan dua admin yang sah.', 403);
        }
        if ($row->executed_at !== null) {
            throw new H2hException('24', 'Persetujuan sudah dijalankan. Muat ulang halaman.', 409);
        }
        if (now()->gte($row->expires_at)) {
            throw new H2hException('24', 'Persetujuan sudah kedaluwarsa. Ajukan ulang.', 409);
        }
        if (DB::table('approval_requests')->where('id', $row->id)->whereNull('executed_at')->update(['executed_at' => now()]) !== 1) {
            throw new H2hException('24', 'Persetujuan sudah dijalankan. Muat ulang halaman.', 409);
        }
        $row->executed_at = DB::table('approval_requests')->where('id', $row->id)->value('executed_at');
        $row->data = $payload;

        return $row;
    }

    /** Benar bila persetujuan sah untuk target ini sudah dijalankan. */
    public static function executed(int $approvalId, string $type, int $targetId): bool
    {
        $row = DB::table('approval_requests')->useWritePdo()->where('id', $approvalId)->first();

        return $row && $row->executed_at !== null && self::approved($row, $type, $targetId) !== null;
    }

    public static function releaseFields(object $grant, string $sn): array
    {
        return [$grant->action_type, (int) $grant->target_id, $grant->data['attempt_id'], $sn,
            (int) $grant->id, (int) $grant->approver_id, $grant->executed_at];
    }

    public static function serialReleased(Transaction $order, string $sn): bool
    {
        if (! $order->sn_release_hash || ! $order->sn_approval_id || $order->status !== 'success') {
            return false;
        }
        $row = DB::table('approval_requests')->useWritePdo()->find($order->sn_approval_id);
        if (! $row || ! $row->executed_at) {
            return false;
        }
        if ($row->action_type === ApprovalService::EXCESS) {
            // Persetujuan biaya tidak boleh mengesampingkan kebijakan kontak, termasuk setelah kebijakan berubah.
            $row->data = self::approved($row, ApprovalService::EXCESS, $order->id);

            return $row->data && $row->data['actual_cost'] === $order->cost && $row->data['max_cost'] === $order->max_cost
                && $order->inspectSerial($sn)[0] === $sn
                && IntegrityKey::verify('sn.excess.v1', self::releaseFields($row, $sn), $order->sn_release_hash);
        }
        $row->data = self::approved($row, 'transaction.release_sn', $order->id);

        return $row->data && IntegrityKey::verify('sn.release.v2', self::releaseFields($row, $sn), $order->sn_release_hash);
    }

    private static function approved(object $row, string $type, int $targetId): ?array
    {
        return self::validDecision($row, $type, $targetId) ? self::payload($row) : null;
    }

    /**
     * Pemeriksaan baca saja untuk laporan, per pesanan. Tidak memberikan izin eksekusi.
     * Dua persetujuan terpakai untuk pesanan yang sama ditolak (null).
     */
    public static function reconciledCosts(array $ids): array
    {
        $result = [];
        foreach (self::executedBatch(ApprovalService::EXCESS, 'target_id', $ids) as [$grant, $payload]) {
            $id = (int) $grant->target_id;
            $result[$id] = array_key_exists($id, $result) || $payload === null ? null : $payload + ['approval_id' => (int) $grant->id];
        }

        return $result;
    }

    /** Versi batch dari executed() untuk laporan, per ID persetujuan: target pesanan dan isi pengajuan. */
    public static function executedPayloads(array $approvalIds, string $type): array
    {
        $result = [];
        foreach (self::executedBatch($type, 'id', $approvalIds) as [$grant, $payload]) {
            if ($payload !== null) {
                $result[(int) $grant->id] = ['target' => (int) $grant->target_id, 'data' => $payload];
            }
        }

        return $result;
    }

    /** @return list<array{0: object, 1: ?array}> */
    private static function executedBatch(string $type, string $column, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $targetType = $type === BinanceReview::ACTION ? 'deposit' : 'transaction';
        $grants = DB::table('approval_requests')->where('target_type', $targetType)->whereIntegerInRaw($column, $ids)
            ->where('action_type', $type)->whereNotNull('executed_at')->get();
        $audits = DB::table('audit_logs')->whereIn('request_id', $grants->pluck('request_id'))->get()->keyBy('request_id');

        return $grants->map(fn ($grant) => [$grant,
            self::validDecision($grant, $type, (int) $grant->target_id)
                // consume() menolak persetujuan kedaluwarsa. Eksekusi sesudah tenggat tidak sah.
                && Carbon::parse($grant->executed_at)->lte(Carbon::parse($grant->expires_at))
                ? self::verifiedPayload($grant, $audits->get($grant->request_id)) : null,
        ])->all();
    }

    private static function validDecision(object $row, string $type, int $targetId): bool
    {
        return $row->action_type === $type && (int) $row->target_id === $targetId && $row->status === 'approved'
            && $row->approver_id !== null && (int) $row->approver_id !== (int) $row->maker_id
            && IntegrityKey::verify('approval.decision', self::decisionFields($row), $row->decision_mac);
    }

    private static function strings(object $row, array $names): array
    {
        $fields = [];
        foreach ($names as $name) {
            $fields[$name] = $row->{$name} === null ? null : (string) $row->{$name};
        }

        return $fields;
    }
}
