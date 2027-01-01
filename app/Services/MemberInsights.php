<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Deposit;
use App\Models\MemberTicket;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Deposits\DepositTracker;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MemberInsights
{
    public const GROUPS = ['ppob' => 'Pulsa & PPOB', 'social' => 'Sosial Media', 'game' => 'Game & Streaming'];

    public const EVENTS = [
        'login.success' => 'Berhasil masuk', 'login.failed' => 'Gagal masuk', 'logout' => 'Keluar',
        'api.key_issued' => 'Kunci API diterbitkan', 'api.key_revoked' => 'Kunci API dicabut',
        'api.settings_updated' => 'Pengaturan API diubah',
    ];

    public static function categories(string $group): array
    {
        return match ($group) {
            'ppob' => ['pulsa', 'data', 'ppob'],
            'game' => ['game', 'streaming', 'voucher', 'digital'],
            'social' => ['social'],
        };
    }

    public static function filter(Builder $orders, string $group): Builder
    {
        return $orders->whereHas('product.category', fn ($q) => $q->whereIn('type', self::categories($group)));
    }

    private function orders(User $user, string $group): Builder
    {
        $query = Transaction::where('user_id', $user->id)->where('mode', 'production')
            ->where('environment', TradingMode::guard());

        return self::filter($query, $group);
    }

    public function ranking(User $user, string $group): array
    {
        $start = now('Asia/Jakarta')->startOfMonth()->utc();
        $items = $this->orders($user, $group)->where('status', 'success')->where('created_at', '>=', $start)
            ->with('product:id,brand,name,sku,deleted_at')
            ->selectRaw('product_id, sku, COUNT(*) AS total, SUM('.Transaction::NET_PRICE.') AS spent')
            ->groupBy('product_id', 'sku')->orderByDesc('total')->orderBy('sku')->orderBy('product_id')
            ->limit(10)->get();

        return compact('group', 'items');
    }

    public function updates(string $group): array
    {
        $items = DB::table('catalog_changes as h')
            ->join('products as p', 'p.id', '=', 'h.product_id')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', TradingMode::guard())->whereNull('p.deleted_at')
            ->whereIn('c.type', self::categories($group))
            ->select('p.name', 'p.brand', 'p.sku', 'p.min_qty', 'h.price', 'h.previous_price', 'h.special_price', 'h.previous_special_price',
                'h.status', 'h.previous_status', 'h.created_at')
            ->latest('h.id')->simplePaginate(25)->withQueryString();

        return compact('group', 'items');
    }

    public function monitoring(User $user, string $group): array
    {
        $base = $this->orders($user, $group);
        $counts = (clone $base)->where('created_at', '>=', now()->subDay())->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');
        $items = $base->where('status', 'pending')->with('product:id,brand,name,deleted_at')
            ->oldest('id')->simplePaginate(20)->withQueryString();

        return compact('group', 'counts', 'items');
    }

    /** Tidak membaca isi tiket, tujuan pesanan, nomor pembayaran atau data dari toko lain. */
    public function notifications(User $member): array
    {
        $items = [];
        $add = static function (string $icon, string $title, string $label, string $url, Carbon $date) use (&$items): void {
            $items[] = [
                'icon' => $icon, 'title' => $title, 'label' => $label, 'url' => $url,
                'time' => $date->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M H:i').' WIB', 'stamp' => $date->timestamp,
            ];
        };
        foreach (Announcement::visible()->latest('published_at')->latest('id')->limit(5)->get(['id', 'title', 'published_at']) as $news) {
            $add('bell', $news->title, 'Pusat Informasi', route('member.information').'#info-'.$news->id, $news->published_at);
        }
        $deposits = Deposit::where('user_id', $member->id)->latest('id')->limit(5)
            ->get(['id', 'method', 'manual_submitted_at', 'status', 'needs_review', 'expired_at', 'updated_at', 'created_at']);
        foreach ($deposits as $bill) {
            $state = DepositTracker::state($bill);
            $title = match ($state) {
                'unpaid' => 'Deposit menunggu pembayaran',
                'submitted' => 'Bukti Binance Pay sedang diperiksa',
                'paid' => 'Saldo deposit sudah masuk',
                'expired' => 'Tagihan deposit kedaluwarsa',
                'failed' => 'Pembayaran deposit gagal',
                default => 'Deposit dalam tinjauan admin',
            };
            $time = $state === 'expired' ? $bill->expired_at : ($bill->updated_at ?? $bill->created_at);
            if ($time) {
                $add('wallet', $title, $bill->method, route('deposits.show', $bill), $time);
            }
        }
        $orders = Transaction::where('user_id', $member->id)->where('mode', 'production')
            ->where('environment', TradingMode::current())->latest('id')->limit(5)
            ->get(['id', 'status', 'refunded_amount', 'created_at', 'updated_at', 'finalized_at']);
        foreach ($orders as $order) {
            $title = match ($order->status) {
                'success' => $order->refunded_amount > 0 ? 'Pesanan selesai dengan refund sebagian' : 'Pesanan berhasil',
                'failed' => 'Pesanan gagal',
                default => 'Pesanan sedang diproses',
            };
            $time = $order->refunded_amount > 0 ? $order->updated_at : ($order->finalized_at ?? $order->created_at);
            if ($time) {
                $add('order', $title, 'Pesanan #'.$order->id, route('orders.show', $order), $time);
            }
        }
        if ($member->can('reseller')) {
            $tickets = MemberTicket::where('user_id', $member->id)->whereIn('status', ['answered', 'closed'])
                ->latest('updated_at')->limit(5)->get(['id', 'status', 'updated_at']);
            foreach ($tickets as $ticket) {
                $add('chat', $ticket->status === 'answered' ? 'Ada balasan dari admin' : 'Tiket bantuan selesai',
                    'Tiket #'.$ticket->id, route('tickets.show', $ticket), $ticket->updated_at);
            }
        }

        return collect($items)->sortByDesc('stamp')->take(10)->values()->all();
    }

    public function announcements(): LengthAwarePaginator
    {
        return Announcement::visible()->latest('published_at')->latest('id')
            ->paginate(10, ['id', 'title', 'body', 'level', 'published_at']);
    }

    public function sessions(User $user, string $currentId, ?string $agent, ?string $ip): array
    {
        $current = ['device' => self::device($agent), 'ip' => $ip];
        $others = null;
        if (config('session.driver') === 'database') {
            // Jangan ambil ID atau isi sesi ke tampilan. Sesi saat ini baru ditulis setelah respons.
            $others = DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $user->id)->where('id', '!=', $currentId)
                ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)
                ->orderByDesc('last_activity')->orderBy('id')
                ->simplePaginate(15, ['user_agent', 'ip_address', 'last_activity'])
                ->through(fn ($row) => [
                    'device' => self::device($row->user_agent), 'ip' => $row->ip_address,
                    'last' => Carbon::createFromTimestamp((int) $row->last_activity, 'Asia/Jakarta')->format('d/m/Y H:i'),
                ]);
        }

        return compact('current', 'others');
    }

    private static function device(?string $agent): string
    {
        $agent = strtolower((string) $agent);
        $browser = match (true) {
            str_contains($agent, 'edg/') || str_contains($agent, 'edga/') || str_contains($agent, 'edgios/') => 'Edge',
            str_contains($agent, 'opr/') => 'Opera',
            str_contains($agent, 'samsungbrowser/') => 'Samsung Internet',
            str_contains($agent, 'firefox/') || str_contains($agent, 'fxios/') => 'Firefox',
            str_contains($agent, 'chrome/') || str_contains($agent, 'crios/') => 'Chrome',
            str_contains($agent, 'safari/') => 'Safari',
            default => 'Browser lain',
        };
        $platform = match (true) {
            str_contains($agent, 'android') => 'Android',
            str_contains($agent, 'iphone') || str_contains($agent, 'ipod') => 'iOS',
            str_contains($agent, 'ipad') => 'iPadOS',
            str_contains($agent, 'windows') => 'Windows',
            str_contains($agent, 'macintosh') => 'macOS',
            str_contains($agent, 'cros') => 'ChromeOS',
            str_contains($agent, 'linux') => 'Linux',
            default => null,
        };

        return $platform ? $browser.' · '.$platform : $browser;
    }

    public function activity(User $user): LengthAwarePaginator
    {
        return DB::table('security_events')->where('user_id', $user->id)
            ->whereIn('event', array_keys(self::EVENTS))->latest('id')->paginate(25, ['ip', 'event', 'created_at']);
    }
}
