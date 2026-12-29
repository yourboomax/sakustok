<?php

namespace App\Services;

use App\Actions\AdminTodo;
use App\Jobs\SendAdminNotice;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AdminNotifications
{
    public const GROUPS = [
        'orders' => 'Pesanan masuk',
        'deposits' => 'Deposit berhasil',
        'review' => 'Kegagalan, refund, dan tinjauan',
        'tickets' => 'Tiket dan balasan member',
        'team' => 'Admin dan persetujuan',
        'members' => 'Member terverifikasi',
    ];

    // Judul, grup email (null untuk panel saja), rute admin. Jangan sertakan tujuan, SN, kode, atau isi tiket.
    private const EVENTS = [
        'order.new' => ['Pesanan baru', 'orders', 'transactions.show'],
        'order.success' => ['Pesanan berhasil', null, 'transactions.show'],
        'order.failed' => ['Pesanan gagal', 'review', 'transactions.show'],
        'order.partial' => ['Pengembalian sebagian', 'review', 'transactions.show'],
        'order.review' => ['Pesanan perlu ditinjau', 'review', 'transactions.show'],
        'deposit.new' => ['Permintaan deposit', null, 'deposits.index'],
        'deposit.paid' => ['Deposit berhasil', 'deposits', 'deposits.index'],
        'deposit.review' => ['Deposit perlu ditinjau', 'review', 'deposits.index'],
        'ticket.new' => ['Tiket bantuan baru', 'tickets', 'tickets.show'],
        'ticket.reply' => ['Balasan member', 'tickets', 'tickets.show'],
        'team.requested' => ['Undangan admin perlu persetujuan', 'team', 'team.index'],
        'team.joined' => ['Admin baru bergabung', 'team', 'team.index'],
        'approval.new' => ['Pengajuan perlu persetujuan', 'team', 'approvals.index'],
        'member.verified' => ['Member terverifikasi', 'members', 'members.show'],
    ];

    public static function deposit(Deposit $bill): void
    {
        if ($bill->environment !== 'live') {
            return;
        }
        if ($bill->wasRecentlyCreated && ! $bill->getChanges()) {
            self::publish('deposit.new', $bill->id, $bill->amount);
        }
        if ($bill->wasChanged('status') && $bill->status === 'paid') {
            self::publish('deposit.paid', $bill->id, $bill->amount);
        }
        if (($bill->wasChanged('needs_review') && $bill->needs_review)
            || ($bill->wasChanged('manual_submitted_at') && $bill->manual_submitted_at)) {
            self::publish('deposit.review', $bill->id, $bill->amount);
        }
    }

    public static function order(Transaction $order, string $state): void
    {
        if ($order->mode === 'production' && $order->environment === 'live') {
            self::publish('order.'.$state, $order->id, $state === 'partial' ? $order->refunded_amount : $order->price);
        }
    }

    public static function publish(string $kind, int $id, ?int $amount = null, ?int $target = null): void
    {
        if (! config('h2h.admin_notifications') || ! isset(self::EVENTS[$kind])) {
            return;
        }
        // Kirim setelah commit terluar. Rollback tidak memicu notifikasi dan gangguan email tidak membatalkan pembayaran.
        DB::afterCommit(static function () use ($kind, $id, $amount, $target) {
            try {
                $identity = ['kind' => $kind, 'source_id' => $id];
                if (! DB::table('admin_notifications')->insertOrIgnore($identity + [
                    'target_id' => $target ?? $id, 'amount' => $amount, 'created_at' => now(),
                ])) {
                    return;
                }
                $group = self::EVENTS[$kind][1];
                if ($group === null) {
                    return;
                }
                $event = DB::table('admin_notifications')->useWritePdo()->where($identity)->value('id');
                $recipients = DB::table('users')->leftJoin('admin_inboxes', 'user_id', '=', 'users.id')
                    ->where('role', 'admin')->where('status', 'active')->whereNotNull('email_verified_at')
                    ->get(['users.id', 'mail_groups']);
                foreach ($recipients as $admin) {
                    if (in_array($group, self::groups($admin->mail_groups), true)) {
                        SendAdminNotice::dispatch($event, $admin->id)->onQueue('webhooks');
                    }
                }
            } catch (Throwable) {
                Log::warning('Pencatatan atau antrean notifikasi admin gagal.', ['kind' => $kind, 'id' => $id]);
            }
        });
    }

    private static function groups(?string $saved): array
    {
        return $saved === null ? array_keys(self::GROUPS) : array_values(array_intersect(array_keys(self::GROUPS), explode(',', $saved)));
    }

    public static function preferences(int $admin): array
    {
        return self::groups(DB::table('admin_inboxes')->where('user_id', $admin)->value('mail_groups'));
    }

    public static function configure(User $admin, array $groups): void
    {
        DB::transaction(function () use ($admin, $groups) {
            AdminAudit::authorize($admin, true);
            $before = self::preferences($admin->id);
            $selected = array_values(array_intersect(array_keys(self::GROUPS), $groups));
            DB::table('admin_inboxes')->upsert([['user_id' => $admin->id, 'mail_groups' => implode(',', $selected)]],
                ['user_id'], ['mail_groups']);
            AdminAudit::record($admin, 'admin.mail.updated', 'user', $admin->id, ['groups' => $before], ['groups' => $selected]);
        });
    }

    public static function markRead(User $admin, int $through): void
    {
        abort_unless($admin->isAdmin(), 403);
        abort_unless(DB::table('admin_notifications')->where('id', $through)->exists(), 422);
        DB::table('admin_inboxes')->insertOrIgnore(['user_id' => $admin->id]);
        DB::table('admin_inboxes')->where('user_id', $admin->id)->where('last_read', '<', $through)->update(['last_read' => $through]);
    }

    public static function feed(User $admin): array
    {
        abort_unless($admin->isAdmin(), 403);
        $seen = (int) DB::table('admin_inboxes')->where('user_id', $admin->id)->value('last_read');
        $items = DB::table('admin_notifications')->latest('id')->limit(12)->get();
        $latest = (int) ($items->first()->id ?? 0);
        $unread = $latest <= $seen ? 0 : DB::table('admin_notifications')->whereBetween('id', [$seen + 1, $latest])
            ->limit(100)->pluck('id')->count();

        return [
            'latest' => $latest, 'seen' => $seen, 'unread' => $unread,
            'items' => $items->map(fn ($row) => self::describe($row))->all(),
            'todo' => AdminTodo::counts(),
        ];
    }

    public static function email(object $row, User $user): ?array
    {
        $group = self::EVENTS[$row->kind][1] ?? null;
        if (! $group || ! $user->isAdmin() || ! in_array($group, self::preferences($user->id), true)) {
            return null;
        }

        return self::describe($row);
    }

    private static function describe(object $row): array
    {
        [$title, , $route] = self::EVENTS[$row->kind];
        $parameters = match ($route) {
            'transactions.show', 'tickets.show', 'members.show' => [$row->target_id],
            'deposits.index' => ['deposit_id' => $row->target_id],
            default => [],
        };

        return [
            'id' => $row->id, 'title' => $title, 'reference' => '#'.$row->target_id,
            'value' => $row->amount === null ? null : 'Rp'.number_format($row->amount, 0, ',', '.'),
            'time' => Carbon::parse($row->created_at)->timezone('Asia/Jakarta')->format('d/m H:i:s').' WIB',
            'url' => route('admin.'.$route, $parameters, false),
        ];
    }
}
