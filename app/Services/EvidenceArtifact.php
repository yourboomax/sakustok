<?php

namespace App\Services;

use App\Models\User;
use finfo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Artefak asli bukti alternatif: ekspor dashboard atau tiket pemasok yang dilampirkan pengaju.
 * Isi dienkripsi, tidak dapat diubah atau dihapus, dan setiap pembukaan diaudit. Artefak tidak
 * pernah dianggap tanda tangan pemasok: keasliannya diperiksa manusia ke sumber resmi.
 */
final class EvidenceArtifact
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const TYPES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    private const FIELDS = ['request_id', 'transaction_id', 'transaction_attempt_id', 'kind', 'reference', 'observed_at',
        'filename', 'mime', 'size', 'sha256', 'uploaded_by', 'uploaded_at'];

    /** Periksa masukan tanpa menulis. @return array{kind: string, reference: string, observed_at: string, sha256: string, mime: string, content: string} */
    public static function validate(array $input): array
    {
        $content = $input['artifact'] ?? null;
        $reference = is_string($input['reference'] ?? null) ? trim($input['reference']) : '';
        $observed = is_string($input['observed_at'] ?? null) ? strtotime($input['observed_at']) : false;
        $mime = is_string($content) && $content !== '' && strlen($content) <= self::MAX_BYTES
            ? (new finfo(FILEINFO_MIME_TYPE))->buffer($content) : null;
        if (! isset(self::TYPES[$mime ?? '']) || ! isset(ApprovalService::EVIDENCE_SOURCES[$input['source'] ?? ''])
            || mb_strlen($reference) < 3 || mb_strlen($reference) > 100 || $observed === false || $observed > now()->getTimestamp() + 60) {
            throw new H2hException('23', 'Lampirkan artefak asli (PDF, PNG, JPG atau WebP, maksimal 2 MB) beserta sumber, nomor referensi dan waktunya.', 422);
        }

        return ['kind' => $input['source'], 'reference' => $reference, 'observed_at' => gmdate('Y-m-d H:i:s', $observed),
            'sha256' => hash('sha256', $content), 'mime' => $mime, 'content' => $content];
    }

    /** Simpan di dalam transaksi pengajuan. @return array ringkasan yang ikut ditandatangani dalam payload pengajuan */
    public static function store(array $valid, int $orderId, int $attemptId, string $requestId, int $makerId): array
    {
        $row = [
            'request_id' => $requestId, 'transaction_id' => $orderId, 'transaction_attempt_id' => $attemptId,
            'kind' => $valid['kind'], 'reference' => $valid['reference'], 'observed_at' => $valid['observed_at'],
            // Nama dari server. Nama asli tidak diperlukan dan dapat memuat data pribadi.
            'filename' => 'bukti-'.substr($valid['sha256'], 0, 12).'.'.self::TYPES[$valid['mime']],
            'mime' => $valid['mime'], 'size' => strlen($valid['content']), 'sha256' => $valid['sha256'],
            'uploaded_by' => $makerId, 'uploaded_at' => now()->utc()->format('Y-m-d H:i:s'),
        ];
        $id = DB::table('evidence_artifacts')->insertGetId($row + [
            'content' => Crypt::encryptString($valid['content']), 'mac' => IntegrityKey::mac('evidence.artifact', self::fields((object) $row)),
        ]);

        return ['id' => $id] + array_intersect_key($row, array_flip(['kind', 'reference', 'observed_at', 'sha256']));
    }

    /** Buka artefak untuk satu admin dan catat pembukaannya. Null bila tidak ada atau tidak utuh. */
    public static function open(User $admin, int $approvalId): ?object
    {
        return DB::transaction(function () use ($admin, $approvalId) {
            $actor = ActiveAccount::lock($admin->id);
            $request = DB::table('approval_requests')->where('id', $approvalId)->where('action_type', 'transaction.evidence')->first();
            $row = $request ? DB::table('evidence_artifacts')->where('request_id', $request->request_id)->first() : null;
            if (! $actor->isAdmin() || ! $row || ! IntegrityKey::verify('evidence.artifact', self::fields($row), $row->mac)) {
                return null;
            }
            $row->content = Crypt::decryptString($row->content);
            if (! hash_equals($row->sha256, hash('sha256', $row->content))) {
                return null;
            }
            $view = ['approval_id' => $approvalId, 'sha256' => $row->sha256, 'viewed_at' => now()->utc()->format('Y-m-d H:i:s')];
            $view['mac'] = IntegrityKey::mac('evidence.viewed', [$actor->id, (int) $row->id, $view]);
            AdminAudit::record($actor, 'evidence.viewed', 'evidence_artifact', (int) $row->id, [], $view);

            return $row;
        });
    }

    public static function viewedBy(int $artifactId, int $adminId): bool
    {
        $views = DB::table('audit_logs')->useWritePdo()->where('action', 'evidence.viewed')->where('subject_type', 'evidence_artifact')
            ->where('subject_id', $artifactId)->where('actor_id', $adminId)->latest('id')->pluck('after');
        foreach ($views as $stored) {
            $view = json_decode($stored, true);
            if (! is_array($view) || ! is_string($view['mac'] ?? null)) {
                continue;
            }
            $mac = $view['mac'];
            unset($view['mac']);
            if (IntegrityKey::verify('evidence.viewed', [$adminId, $artifactId, $view], $mac)) {
                return true;
            }
        }

        return false;
    }

    private static function fields(object $row): array
    {
        return array_map(fn ($name) => (string) $row->{$name}, array_combine(self::FIELDS, self::FIELDS));
    }
}
