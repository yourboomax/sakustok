<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AnnouncementService
{
    private const AUDITED = ['title', 'level', 'is_published', 'active_until'];

    /** Simpan dan audit di satu transaksi. Pelaksana dan pengumuman dikunci sebelum nilai lama dibaca. */
    public function save(User $actor, ?int $id, array $data, bool $published): Announcement
    {
        return DB::transaction(function () use ($actor, $id, $data, $published) {
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $announcement = $id === null ? new Announcement : Announcement::lockForUpdate()->findOrFail($id);
            $before = $id === null ? [] : $announcement->only(self::AUDITED);
            $announcement->fill([
                'title' => $data['title'], 'body' => $data['body'], 'level' => $data['level'],
                'is_published' => $published, 'active_until' => empty($data['active_until']) ? null
                    : CarbonImmutable::parse($data['active_until'], 'Asia/Jakarta')->utc(), 'author_id' => $actor->id,
                // Terbit pertama kali diisi waktunya sekali; menonaktifkan menyembunyikannya kembali.
                'published_at' => $published ? $announcement->published_at ?? now() : null,
            ])->save();
            AdminAudit::record($actor, 'announcement.saved', 'announcement', (int) $announcement->id, $before, $announcement->only(self::AUDITED));

            return $announcement;
        }, 3);
    }
}
