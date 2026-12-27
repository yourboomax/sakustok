<?php

namespace App\Http\Controllers;

use App\Models\MemberTransfer;
use App\Services\MemberNetwork;
use App\Services\WalletService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class TransferController extends Controller
{
    public function __construct(private WalletService $wallet) {}

    public function index(Request $request, MemberNetwork $network): View
    {
        $input = $request->validate(['penerima' => ['nullable', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:60']]);
        $member = $request->user();
        $kind = $request->routeIs('vouchers.create') ? 'voucher' : 'transfer';
        $query = $network->downlines($member->id, $input['q'] ?? null)->where('u.status', 'active')
            ->whereNotNull('u.email_verified_at');
        $recipients = $query->limit(31)->get();
        if (isset($input['penerima'])) {
            $selected = $network->downlines($member->id)->where('u.id', $input['penerima'])
                ->where('u.status', 'active')->whereNotNull('u.email_verified_at')->firstOrFail();
            $recipients = $recipients->reject(fn ($row) => $row->id === $selected->id)->prepend($selected);
        }

        return view('member.transfers', [
            'kind' => $kind, 'recipients' => $recipients, 'enabled' => WalletService::transfersEnabled(),
            'balance' => $this->wallet->amount($member->id), 'requestId' => (string) Str::uuid(),
            'history' => MemberTransfer::where('sender_id', $member->id)->where('kind', $kind)
                ->latest('id')->simplePaginate(10)->withQueryString(),
        ]);
    }

    public function review(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'in:transfer,voucher'], 'recipient_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'], 'request_id' => ['required', 'uuid'],
        ], ['amount.*' => 'Isi nominal rupiah bulat, minimal Rp1 dan maksimal 12 angka.', 'recipient_id.*' => 'Pilih downline penerima.']);
        $data = $this->wallet->reviewTransfer($request->user(), (int) $input['recipient_id'], $input['kind'],
            (int) $input['amount'], $input['request_id']);

        // Layar tinjau punya URL sendiri. Kesalahan PIN tidak mengulang POST atau menukar tujuan di tab lain.
        $id = (string) Str::uuid();
        $recent = array_slice($request->session()->get('transfer_reviews', []), -3, null, true);
        $recent[$id] = $data + ['owner' => $request->user()->id, 'until' => now()->addMinutes(10)->timestamp];
        $request->session()->put('transfer_reviews', $recent);

        return to_route('transfers.check', $id);
    }

    public function check(Request $request, string $id): View|RedirectResponse
    {
        $data = $request->session()->get('transfer_reviews.'.$id);
        if (! $data || $data['owner'] !== $request->user()->id || now()->timestamp >= $data['until']) {
            return to_route('transfers.index')->withErrors(['review' => 'Tinjauan berakhir. Periksa kembali pengiriman.']);
        }

        return view('member.transfer-review', $data + ['balance' => $this->wallet->amount($request->user()->id)]);
    }

    public function confirm(Request $request): View|RedirectResponse
    {
        $input = $request->validate([
            'review' => ['required', 'string', 'max:4096'], 'pin' => ['required', 'string', 'digits:6'],
            'otp' => ['nullable', 'string', 'digits:6'],
        ]);
        $result = $this->wallet->confirmTransfer($request->user(), $input['review'], $input['pin'], $input['otp'] ?? null);
        foreach ($request->session()->get('transfer_reviews', []) as $id => $item) {
            if ($item['review'] === $input['review']) {
                $request->session()->forget('transfer_reviews.'.$id);
            }
        }
        $transfer = $result['transfer'];
        if ($result['code']) {
            return view('member.voucher-created', $result);
        }

        return to_route($transfer->kind === 'voucher' ? 'vouchers.create' : 'transfers.index')->with('notice',
            $transfer->reference().($result['duplicate'] ? ' sudah diproses. Saldo tidak dipotong lagi.' : ' berhasil dikirim.'));
    }

    public function vouchers(Request $request): View
    {
        return view('member.redeem', [
            'balance' => $this->wallet->amount($request->user()->id),
            'history' => MemberTransfer::where('recipient_id', $request->user()->id)->where('kind', 'voucher')
                ->whereIn('status', ['held', 'paid'])->latest('id')->simplePaginate(10),
        ]);
    }

    public function redeem(Request $request): RedirectResponse
    {
        $input = $request->validate(['voucher_code' => ['required', 'string', 'max:64', 'regex:/\A[a-fA-F0-9 -]+\z/']],
            ['voucher_code.*' => 'Masukkan kode voucher dari pengirim.']);
        $transfer = $this->wallet->redeemVoucher($request->user(), $input['voucher_code']);

        return to_route('vouchers.index')->with('notice', $transfer->reference().($transfer->status === 'expired'
            ? ' kedaluwarsa. Saldo kembali ke pengirim.' : ' sudah masuk ke saldo Anda. Cek Mutasi saldo untuk rinciannya.'));
    }

    public function cancel(Request $request, int $transfer): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']]);
        $voucher = $this->wallet->cancelVoucher($request->user(), $transfer);

        return to_route('vouchers.create')->with('notice', $voucher->reference().' ditutup. Dana kembali ke saldo Anda.');
    }
}
