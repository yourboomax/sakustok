<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\MemberTicket;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MemberSupport
{
    private function visible(User $actor, bool $admin): Builder
    {
        if ($admin) {
            abort_unless($actor->isAdmin(), 403);

            return MemberTicket::query();
        }
        MemberNetwork::ensureActive($actor);

        return MemberTicket::where('user_id', $actor->id);
    }

    public function tickets(User $actor, bool $admin, array $filters): array
    {
        $base = $this->visible($actor, $admin)->when($filters['topic'] ?? null, fn ($q, $v) => $q->where('topic', $v));
        $counts = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $tickets = $base->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest('updated_at')->latest('id')->paginate(15)->withQueryString();

        return compact('tickets', 'counts', 'admin');
    }

    public function detail(User $actor, bool $admin, int $ticketId): array
    {
        $ticket = $this->visible($actor, $admin)->findOrFail($ticketId);
        $messages = DB::table('ticket_replies')->where('ticket_id', $ticket->id)->latest('id')
            ->simplePaginate(25, ['by_admin', 'body', 'created_at'])->withQueryString();
        $messages->setCollection($messages->getCollection()->reverse()->values());
        $reference = $this->reference($ticket->user_id, $ticket->topic, $ticket->transaction_id ?? $ticket->deposit_id);

        return compact('ticket', 'messages', 'admin', 'reference');
    }

    /** Hanya ID dan referensi milik member. Jangan lampirkan data tujuan, SN atau bukti mentah. */
    public function reference(int $userId, string $topic, ?int $id): ?string
    {
        return match ($topic) {
            'order' => Transaction::where('user_id', $userId)->where('mode', 'production')
                ->findOrFail($id, ['id', 'trx_id'])->trx_id,
            'deposit' => Deposit::where('user_id', $userId)->findOrFail($id, ['id', 'merchant_ref'])->merchant_ref,
            default => null,
        };
    }

    public function activeFor(int $userId, string $topic, ?int $reference, bool $lock = false): ?MemberTicket
    {
        if (! in_array($topic, ['order', 'deposit'], true) || $reference === null) {
            return null;
        }
        $field = $topic === 'order' ? 'transaction_id' : 'deposit_id';

        return MemberTicket::where('user_id', $userId)->where($field, $reference)->where('status', '!=', 'closed')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function open(User $user, array $input): MemberTicket
    {
        $topic = $input['topic'];
        $subject = trim($input['subject']);
        $body = trim($input['body']);
        if ($topic === 'website') {
            $subject = MemberTicket::PACKAGES[$input['package']].' · '.$subject;
            $body = 'Domain yang diinginkan — '.($input['domain'] ?? 'Belum ditentukan')."\n\n".$body;
        }
        $this->checkContents($subject."\n".$body);

        return DB::transaction(function () use ($user, $input, $subject, $topic, $body) {
            $owner = ActiveAccount::lock($user->id, exclusive: true);
            MemberNetwork::ensureActive($owner);
            $ref = in_array($topic, ['order', 'deposit'], true) ? (int) ($input['reference'] ?? 0) : null;
            $this->reference($owner->id, $topic, $ref);

            $existing = MemberTicket::where('user_id', $owner->id)->where('request_id', $input['request_id'])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->subject !== $subject || $existing->topic !== $topic
                    || ($existing->transaction_id ?? $existing->deposit_id) !== $ref
                    || DB::table('ticket_replies')->where('ticket_id', $existing->id)->oldest('id')->value('body') !== $body) {
                    throw new H2hException('24', 'Formulir sudah dikirim dengan data berbeda. Buka formulir baru.');
                }

                return $existing;
            }
            if (DB::table('ticket_replies')->where('actor_id', $owner->id)->where('request_id', $input['request_id'])->exists()) {
                throw new H2hException('24', 'Formulir sudah dikirim. Mulai lagi dari halaman tiket.');
            }
            if ($active = $this->activeFor($owner->id, $topic, $ref, lock: true)) {
                throw new H2hException('24', 'Sudah ada tiket '.$active->reference().' untuk referensi ini. Balas melalui Tiket bantuan.');
            }
            $ticket = MemberTicket::create([
                'user_id' => $owner->id, 'topic' => $topic, 'subject' => $subject, 'request_id' => $input['request_id'],
                'status' => 'open', 'transaction_id' => $topic === 'order' ? $ref : null, 'deposit_id' => $topic === 'deposit' ? $ref : null,
            ]);
            $this->message($owner, $ticket, $input['request_id'], $body, false);

            return $ticket;
        }, 3);
    }

    public function reply(User $actor, bool $admin, int $ticketId, array $input): void
    {
        $body = trim($input['body']);
        $this->checkContents($body);
        DB::transaction(function () use ($actor, $admin, $ticketId, $input, $body) {
            $ticket = $this->lock($actor, $admin, $ticketId);
            $previous = DB::table('ticket_replies')->where('actor_id', $actor->id)->where('request_id', $input['request_id'])
                ->lockForUpdate()->first();
            if ($previous) {
                if ($previous->ticket_id !== $ticket->id || $previous->body !== $body) {
                    throw new H2hException('24', 'Formulir ini sudah dikirim. Muat ulang percakapan.');
                }

                return;
            }
            if ($ticket->status === 'closed') {
                throw new H2hException('24', 'Tiket sudah ditutup. Buat tiket baru bila masih ada kendala.');
            }
            $this->message($actor, $ticket, $input['request_id'], $body, $admin);
            $ticket->forceFill(['status' => $admin ? 'answered' : 'open', 'updated_at' => now()])->save();
            if ($admin) {
                AdminAudit::record($actor, 'ticket.replied', 'member_ticket', $ticket->id, [], ['status' => 'answered']);
            }
        }, 3);
    }

    public function close(User $actor, bool $admin, int $ticketId): void
    {
        DB::transaction(function () use ($actor, $admin, $ticketId) {
            $ticket = $this->lock($actor, $admin, $ticketId);
            if ($ticket->status === 'closed') {
                return;
            }
            $before = $ticket->status;
            $ticket->update(['status' => 'closed']);
            if ($admin) {
                AdminAudit::record($actor, 'ticket.closed', 'member_ticket', $ticket->id, ['status' => $before], ['status' => 'closed']);
            }
        }, 3);
    }

    private function lock(User $actor, bool $admin, int $id): MemberTicket
    {
        $account = ActiveAccount::lock($actor->id, exclusive: true);

        return $this->visible($account, $admin)->lockForUpdate()->findOrFail($id);
    }

    private function checkContents(string $value): void
    {
        if (preg_match('~\bsks_(?:test|dev|prod)_[a-z0-9]{12,}|\b[a-f0-9]{64}\b|otpauth://|\b(?:[a-f0-9]{4}[- ]?){7}[a-f0-9]{4}\b~i', $value)
            || preg_match('/\b(?:PIN|OTP|password|kata sandi|API[ _-]?key|secret)\s*[:=]\s*\S+|\b(?:PIN|OTP|kode verifikasi)(?: saya)?\s+[0-9]{4,8}\b/i', $value)) {
            throw ValidationException::withMessages(['body' => 'Hapus kunci, kata sandi, PIN, kode voucher atau kode rahasia dari pesan.']);
        }
    }

    private function message(User $actor, MemberTicket $ticket, string $requestId, string $body, bool $admin): void
    {
        $id = DB::table('ticket_replies')->insertGetId([
            'ticket_id' => $ticket->id, 'actor_id' => $actor->id, 'by_admin' => $admin,
            'request_id' => $requestId, 'body' => $body, 'created_at' => now(),
        ]);
        if (! $admin) {
            AdminNotifications::publish($ticket->wasRecentlyCreated ? 'ticket.new' : 'ticket.reply', $id, target: $ticket->id);
        }
    }
}
