<?php

namespace App\Services;

use App\Models\MemberTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MemberNetwork
{
    public function setAccess(User $admin, User $member, bool $enable, string $reason): void
    {
        DB::transaction(function () use ($admin, $member, $enable, $reason) {
            AdminAudit::authorize($admin);
            $target = User::where('role', 'member')->lockForUpdate()->findOrFail($member->id);
            if ($enable) {
                self::ensureActive($target);
            }
            if ($target->hasPremium() === $enable || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
                throw new H2hException('23', 'Periksa status akses Premium dan alasan perubahan.');
            }
            $target->forceFill(['partner_code' => $enable ? strtoupper(Str::random(16)) : null])->save();
            AdminAudit::record($admin, 'member.premium_changed', 'user', $target->id, ['premium' => ! $enable],
                ['premium' => $enable, 'reason' => trim($reason)]);
        }, 3);
    }

    public static function label(object $member): string
    {
        return ($member->store_name ?: 'Member').' · #'.$member->id;
    }

    public static function ensureActive(?User $member): void
    {
        if (! $member || $member->role !== 'member' || $member->isFrozen() || ! $member->hasVerifiedEmail()) {
            throw new H2hException('13', 'Akun member tidak tersedia untuk tindakan ini.', 403);
        }
    }

    public static function ensureSponsor(User $member): void
    {
        self::ensureActive($member);
        if (! $member->hasPremium()) {
            throw new H2hException('13', 'Izin Premium belum aktif. Hubungi admin untuk mengajukan akses.', 403);
        }
    }

    public function sponsor(int $memberId): ?object
    {
        return DB::table('reseller_links as l')->join('users as u', 'u.id', '=', 'l.sponsor_id')
            ->where('l.member_id', $memberId)->first(['u.id', 'u.store_name', 'l.created_at as joined_at']);
    }

    public function downlines(int $sponsorId, ?string $search = null)
    {
        return DB::table('reseller_links as l')->join('users as u', 'u.id', '=', 'l.member_id')
            ->where('l.sponsor_id', $sponsorId)->where('u.role', 'member')
            ->select(['u.id', 'u.store_name', 'u.status', 'u.email_verified_at as verified_at', 'l.created_at as joined_at'])
            ->when(filled($search), fn ($query) => $query->where(function ($query) use ($search) {
                $query->where('u.store_name', 'like', '%'.$search.'%');
                if (ctype_digit($search) && strlen($search) < 19) {
                    $query->orWhere('u.id', (int) $search);
                }
            }))
            ->latest('l.id');
    }

    public function invitation(User $user, string $code): User
    {
        self::ensureActive($user);
        $sponsor = User::where('partner_code', strtoupper(trim($code)))->where('id', '!=', $user->id)
            ->where('role', 'member')->where('status', 'active')->whereNotNull('email_verified_at')
            ->first(['id', 'store_name']);
        if (! $sponsor) {
            throw new H2hException('23', 'Kode undangan tidak berlaku. Periksa kembali dengan pengundang.');
        }

        return $sponsor;
    }

    public function join(User $user, string $code, int $sponsorId): void
    {
        DB::transaction(function () use ($user, $code, $sponsorId) {
            $this->lockNetwork();
            if ($this->invitation($user, $code)->id !== $sponsorId) {
                throw new H2hException('23', 'Undangan tidak cocok dengan pengundang.');
            }
            [$sponsor, $member] = $this->lockPair($sponsorId, $user->id);
            self::ensureSponsor($sponsor);
            if (! hash_equals($sponsor->partner_code, strtoupper(trim($code)))) {
                throw new H2hException('23', 'Kode undangan sudah tidak berlaku.');
            }
            if (DB::table('reseller_links')->where('member_id', $member->id)->lockForUpdate()->exists()) {
                throw new H2hException('24', 'Akun sudah terhubung dengan pengundang.');
            }
            $seen = [$member->id => true];
            $parent = $sponsor->id;
            while ($parent !== null) {
                if (isset($seen[$parent])) {
                    throw new H2hException('23', 'Hubungan ini akan membentuk lingkaran downline.');
                }
                $seen[$parent] = true;
                $parent = DB::table('reseller_links')->where('member_id', $parent)->sharedLock()->value('sponsor_id');
            }

            DB::table('reseller_links')->insert(['sponsor_id' => $sponsor->id, 'member_id' => $member->id, 'created_at' => now()]);
            AdminAudit::note($member, 'network.joined', 'user', $sponsor->id, ['member_id' => $member->id]);
        }, 3);
    }

    public function leave(User $user, int $sponsorId): void
    {
        DB::transaction(function () use ($user, $sponsorId) {
            $this->lockNetwork();
            $member = ActiveAccount::lock($user->id, exclusive: true);
            self::ensureActive($member);
            if (MemberTransfer::where('sender_id', $sponsorId)->where('recipient_id', $member->id)->where('status', 'held')->lockForUpdate()->exists()) {
                throw new H2hException('24', 'Masih ada voucher aktif. Tukarkan, minta pembatalan, atau tunggu kedaluwarsa.');
            }
            if (DB::table('reseller_links')->where('member_id', $member->id)->where('sponsor_id', $sponsorId)->delete() !== 1) {
                throw new H2hException('23', 'Hubungan downline sudah berubah.');
            }
            AdminAudit::note($member, 'network.left', 'user', $sponsorId, ['member_id' => $member->id]);
        }, 3);
    }

    /** Serialisasi perubahan struktur saja supaya dua undangan serentak tidak membentuk siklus. */
    private function lockNetwork(): void
    {
        DB::table('settings')->upsert([['key' => 'reseller_network_lock', 'value' => '1']], ['key'], ['value']);
    }

    /** Kunci kedua akun dengan urutan yang sama sebelum memeriksa status atau memindahkan dana. */
    public function lockPair(int $sender, int $receiver): array
    {
        if ($sender === $receiver) {
            throw new H2hException('23', 'Pilih penerima selain akun sendiri.');
        }
        $ids = [$sender, $receiver];
        sort($ids, SORT_NUMERIC);
        $users = [];
        foreach ($ids as $id) {
            $users[$id] = User::lockForUpdate()->find($id);
            self::ensureActive($users[$id]);
        }

        return [$users[$sender], $users[$receiver]];
    }

    public function lockRecipient(User $sender, int $recipientId): array
    {
        // Jangan mengunci akun di luar jaringan atau membedakan ID yang tidak dikenal.
        if (! DB::table('reseller_links')->where('sponsor_id', $sender->id)->where('member_id', $recipientId)->exists()) {
            throw new H2hException('23', 'Pilih penerima dari downline aktif Anda.');
        }
        [$source, $recipient] = $this->lockPair($sender->id, $recipientId);
        self::ensureSponsor($source);
        $link = DB::table('reseller_links')->where('sponsor_id', $source->id)->where('member_id', $recipient->id)
            ->lockForUpdate()->first();
        if (! $link) {
            throw new H2hException('23', 'Pilih penerima dari downline aktif Anda.');
        }

        return [$source, $recipient, (int) $link->id];
    }
}
