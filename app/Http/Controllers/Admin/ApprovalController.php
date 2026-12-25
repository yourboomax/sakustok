<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApprovalDecisionRequest;
use App\Http\Requests\Admin\ApprovalProposalRequest;
use App\Http\Requests\Admin\WebhookResendRequest;
use App\Models\Transaction;
use App\Services\ApprovalService;
use App\Services\EvidenceArtifact;
use App\Services\TransactionProcessor;
use App\Services\WebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ApprovalController extends Controller
{
    public function index(TransactionProcessor $processor): View
    {
        $requests = DB::table('approval_requests')->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id')->paginate(25);
        $names = DB::table('users')->whereIn('id', $requests->getCollection()->flatMap(fn ($row) => [$row->maker_id, $row->approver_id])->filter())
            ->pluck('email', 'id');
        // Pemeriksa harus melihat SN asli dari bukti pemasok sebelum melepasnya.
        $serials = $requests->getCollection()->where('status', 'pending')->where('action_type', 'transaction.release_sn')
            ->mapWithKeys(fn ($row) => [$row->id => ($order = Transaction::find($row->target_id)) ? $processor->heldValue($order) : null]);

        return view('admin.approvals', compact('requests', 'names', 'serials') + ['types' => ApprovalService::TYPES]);
    }

    public function store(ApprovalProposalRequest $request, Transaction $transaction, ApprovalService $approvals): RedirectResponse
    {
        $data = $request->validated();
        $input = match ($data['type']) {
            ApprovalService::EXCESS => ['note' => $data['note']],
            'transaction.evidence' => [
                'artifact' => $request->file('artifact')->getContent(), 'source' => $data['source'], 'reference' => $data['reference'],
                // Formulir memakai WIB.
                'observed_at' => Carbon::parse($data['observed_at'], 'Asia/Jakarta')->toIso8601String(), 'statement' => $data['statement'],
            ],
            default => [],
        };
        $approvals->propose($request->user(), $data['type'], $transaction->id, $input, $data['reason'], $data['request_id'], $data['otp']);

        return redirect()->route('admin.approvals.index')->with('notice', 'Pengajuan tersimpan. Menunggu persetujuan admin lain.');
    }

    public function decide(ApprovalDecisionRequest $request, int $approval, ApprovalService $approvals): RedirectResponse
    {
        $data = $request->validated();
        $arguments = [$request->user(), $approval, $data['decision_request_id'], $data['reason'], $data['otp'], $data['check'] ?? []];
        $status = $data['decision'] === 'approve' ? $approvals->approve(...$arguments) : $approvals->reject(...$arguments);

        // Pesan mengikuti status yang tersimpan, bukan tombol yang ditekan.
        return back()->with('notice', match ($status) {
            'approved' => 'Pengajuan disetujui dan dijalankan.',
            'rejected' => 'Pengajuan ditolak. Tidak ada yang dijalankan.',
        });
    }

    public function artifact(Request $request, int $approval): Response
    {
        $file = EvidenceArtifact::open($request->user(), $approval);
        abort_if($file === null, 404);

        return response($file->content, 200, [
            'Content-Type' => $file->mime, 'Content-Disposition' => 'attachment; filename="'.$file->filename.'"',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function resendWebhook(WebhookResendRequest $request, Transaction $transaction, WebhookService $webhooks): RedirectResponse
    {
        $data = $request->validated();
        $webhooks->resendEvent($request->user(), $transaction, $data['event_id'], $data['reason'], $data['request_id']);

        return back()->with('notice', 'Event webhook dijadwalkan untuk dikirim ulang.');
    }
}
