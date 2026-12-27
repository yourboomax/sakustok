<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MemberTicket extends Model
{
    public const SUBJECTS = [
        'order' => 'Transaksi', 'deposit' => 'Deposit', 'api' => 'Integrasi API',
        'network' => 'Premium & downline', 'account' => 'Akun & keamanan', 'other' => 'Lainnya',
    ];

    public const TOPICS = self::SUBJECTS + ['website' => 'Pembuatan website'];

    public const STATES = ['open' => 'Menunggu admin', 'answered' => 'Dijawab admin', 'closed' => 'Selesai'];

    public const PACKAGES = [
        'store' => 'Toko top up baru', 'integration' => 'Integrasi toko yang ada', 'consultation' => 'Konsultasi kebutuhan',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['request_id'];

    public function reference(): string
    {
        return 'TKT-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
