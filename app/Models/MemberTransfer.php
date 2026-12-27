<?php

namespace App\Models;

use App\Services\IntegrityKey;
use Illuminate\Database\Eloquent\Model;

final class MemberTransfer extends Model
{
    public const STATUSES = ['held' => 'Belum ditukar', 'paid' => 'Diterima', 'cancelled' => 'Dibatalkan', 'expired' => 'Kedaluwarsa'];

    protected $guarded = ['id'];

    protected $hidden = ['code_hash', 'source_mac', 'request_id'];

    protected $casts = [
        'amount' => 'integer', 'sender_id' => 'integer', 'recipient_id' => 'integer',
        'expires_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime',
    ];

    private function source(): array
    {
        return [$this->request_id, $this->sender_id, $this->recipient_id, $this->kind, $this->amount,
            $this->code_hash, $this->expires_at?->timestamp];
    }

    public function seal(): void
    {
        $this->source_mac = IntegrityKey::mac('member.transfer', $this->source());
    }

    public function isIntact(): bool
    {
        return IntegrityKey::verify('member.transfer', $this->source(), $this->source_mac);
    }

    public function reference(): string
    {
        return ($this->kind === 'voucher' ? 'VCR-' : 'TRF-').str_pad((string) $this->id, 7, '0', STR_PAD_LEFT);
    }
}
