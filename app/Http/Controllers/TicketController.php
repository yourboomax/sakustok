<?php

namespace App\Http\Controllers;

use App\Models\MemberTicket;
use App\Services\MemberSupport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TicketController extends Controller
{
    public function __construct(private MemberSupport $support) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(MemberTicket::STATES))],
            'topic' => ['nullable', Rule::in(array_keys(MemberTicket::TOPICS))],
        ]);
        $admin = $request->routeIs('admin.*');

        return view($admin ? 'admin.tickets' : 'member.tickets', $this->support->tickets($request->user(), $admin, $filters));
    }

    public function create(Request $request): View|RedirectResponse
    {
        $input = $request->validate([
            'topic' => ['nullable', Rule::in(array_keys(MemberTicket::SUBJECTS))],
            'reference' => ['required_if:topic,order,deposit', 'nullable', 'integer', 'min:1'],
        ]);
        $topic = $input['topic'] ?? 'other';
        $reference = $this->support->reference($request->user()->id, $topic, $input['reference'] ?? null);

        if ($active = $this->support->activeFor($request->user()->id, $topic, $input['reference'] ?? null)) {
            return to_route('tickets.show', $active->id)->with('notice', 'Tiket untuk referensi ini masih terbuka. Lanjutkan percakapan di sini.');
        }

        return view('member.ticket-new', ['topic' => $topic, 'reference' => $reference, 'requestId' => (string) Str::uuid()]);
    }

    public function website(Request $request): View
    {
        return view('member.website', [
            'requestId' => (string) Str::uuid(),
            'recent' => MemberTicket::where('user_id', $request->user()->id)->where('topic', 'website')->latest('id')->limit(3)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $website = $request->routeIs('website.store');
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'subject' => ['required', 'string', 'min:3', $website ? 'max:60' : 'max:120'],
            'body' => ['required', 'string', 'min:10', 'max:3000'],
            ...($website ? [
                'package' => ['required', Rule::in(array_keys(MemberTicket::PACKAGES))],
                'domain' => ['nullable', 'string', 'max:120', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,28}\z/i'],
            ] : [
                'topic' => ['required', Rule::in(array_keys(MemberTicket::SUBJECTS))],
                'reference' => ['required_if:topic,order,deposit', 'nullable', 'integer', 'min:1'],
            ]),
        ], [
            'subject.*' => $website ? 'Isi nama toko dalam 3 sampai 60 karakter.' : 'Tulis judul dalam 3 sampai 120 karakter.',
            'body.*' => 'Jelaskan kebutuhan Anda dalam 10 sampai 3.000 karakter.',
            'domain.*' => 'Tulis nama domain saja, misalnya tokosaya.id.',
            'reference.*' => 'Pilih transaksi atau deposit melalui halaman riwayat.',
        ]);
        if ($website) {
            $input['topic'] = 'website';
        }
        $ticket = $this->support->open($request->user(), $input);

        return to_route('tickets.show', $ticket->id)->with('notice', $website
            ? 'Permintaan website diterima. Diskusikan cakupan dan biaya di tiket ini.'
            : 'Tiket diterima. Pantau balasan admin di sini.');
    }

    public function show(Request $request, int $ticket): View
    {
        $admin = $request->routeIs('admin.*');

        return view($admin ? 'admin.ticket' : 'member.ticket', [
            ...$this->support->detail($request->user(), $admin, $ticket),
            'requestId' => (string) Str::uuid(),
        ]);
    }

    public function reply(Request $request, int $ticket): RedirectResponse
    {
        $input = $request->validate(['request_id' => ['required', 'uuid'], 'body' => ['required', 'string', 'max:3000']],
            ['body.*' => 'Tulis balasan sampai 3.000 karakter.']);
        $admin = $request->routeIs('admin.*');
        $this->support->reply($request->user(), $admin, $ticket, $input);

        return to_route($admin ? 'admin.tickets.show' : 'tickets.show', $ticket)->with('notice', 'Balasan tersimpan.');
    }

    public function close(Request $request, int $ticket): RedirectResponse
    {
        $admin = $request->routeIs('admin.*');
        $this->support->close($request->user(), $admin, $ticket);

        return to_route($admin ? 'admin.tickets.show' : 'tickets.show', $ticket)->with('notice', 'Tiket ditutup.');
    }
}
