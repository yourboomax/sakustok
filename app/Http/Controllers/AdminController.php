<?php

namespace App\Http\Controllers;

use App\Actions\AdminPanel;
use App\Http\Requests\Admin\AnnouncementRequest;
use App\Http\Requests\Admin\BulkProductRequest;
use App\Http\Requests\Admin\CatalogRequest;
use App\Http\Requests\Admin\CompanySettingsRequest;
use App\Http\Requests\Admin\DepositActivationRequest;
use App\Http\Requests\Admin\DepositMethodsRequest;
use App\Http\Requests\Admin\DepositTariffRequest;
use App\Http\Requests\Admin\LogRetentionRequest;
use App\Http\Requests\Admin\MemberActionRequest;
use App\Http\Requests\Admin\MemberIndexRequest;
use App\Http\Requests\Admin\MemberProfileRequest;
use App\Http\Requests\Admin\ReconcileRequest;
use App\Http\Requests\Admin\RestoreLevelRequest;
use App\Http\Requests\Admin\RestoreSellerRequest;
use App\Http\Requests\Admin\ReviewRequest;
use App\Http\Requests\Admin\SellerRequest;
use App\Http\Requests\Admin\SettingRequest;
use App\Models\Announcement;
use App\Models\Category;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminBulkCatalog;
use App\Services\AdminCatalog;
use App\Services\AdminMemberService;
use App\Services\AdminOperations;
use App\Services\AdminReconciliationService;
use App\Services\AdminTransactionService;
use App\Services\AnnouncementService;
use App\Services\ApprovalService;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositTariff;
use App\Services\LogRetention;
use App\Services\MemberLevel;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController
{
    public function __construct(private AdminPanel $panel, private AdminOperations $operations) {}

    public function index(Request $request): View
    {
        return view('admin.index', $this->panel->dashboard($request->only('period', 'from', 'until')));
    }

    public function refresh(Request $request, SupplierDriver $driver): RedirectResponse
    {
        $this->operations->refresh($request->user(), $driver);

        return back()->with('notice', 'Saldo pemasok diperbarui.');
    }

    public function transfers(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:held,paid,cancelled,expired,overdue'],
            'kind' => ['nullable', 'in:transfer,voucher'],
            'member' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'regex:/\A(?:TRF|VCR)-[0-9]{1,18}\z/i'],
        ], ['reference.regex' => 'Gunakan nomor pengiriman, misalnya VCR-0000123 atau TRF-0000456.']);

        return view('admin.transfers', $this->panel->transfers($filters));
    }

    public function members(MemberIndexRequest $request): View
    {
        return view('admin.members', $this->panel->members($request->validated()));
    }

    public function memberForm(?User $member = null): View
    {
        abort_if($member && $member->role !== 'member', 404);

        return view('admin.member-form', compact('member'));
    }

    public function storeMember(MemberProfileRequest $request, AdminMemberService $service): RedirectResponse
    {
        $member = $service->create($request->user(), $request->validated());
        $sent = $service->sendAccessLinks($member);

        return to_route('admin.members.show', $member)->with('notice', $sent
            ? 'Member dibuat. Tautan atur kata sandi dan verifikasi telah dikirim ke email member.'
            : 'Member sudah dibuat, tetapi pengiriman email belum lengkap. Minta member memakai Lupa Kata Sandi dan mengirim ulang verifikasi setelah masuk.');
    }

    public function saveMemberProfile(MemberProfileRequest $request, User $member, AdminMemberService $service): RedirectResponse
    {
        $service->update($request->user(), $member, $request->safe()->except('password'));

        return to_route('admin.members.show', $member)->with('notice', 'Data member diperbarui dan tercatat di log audit.');
    }

    public function member(User $member): View
    {
        return view('admin.member', $this->panel->member($member));
    }

    public function updateMember(MemberActionRequest $request, User $member): RedirectResponse
    {
        $this->operations->member($request->user(), $member, $request->safe()->except('password'));

        return back()->with('notice', $request->validated('action') === 'adjust'
            ? 'Koreksi saldo diajukan. Saldo berubah setelah admin lain menyetujui di halaman Persetujuan.'
            : 'Perubahan member sudah tercatat.');
    }

    public function transactions(MemberIndexRequest $request): View
    {
        return view('admin.transactions', $this->panel->orders($request->validated()));
    }

    public function announcements(): View
    {
        return view('admin.announcements', $this->panel->announcements());
    }

    public function saveAnnouncement(AnnouncementRequest $request, AnnouncementService $service, ?Announcement $announcement = null): RedirectResponse
    {
        $announcement = $service->save($request->user(), $announcement?->id, $request->validated(), $request->boolean('is_published'));

        return back()->with('notice', $announcement->wasRecentlyCreated ? 'Pengumuman dibuat.' : 'Pengumuman diperbarui.');
    }

    public function exportTransactions(MemberIndexRequest $request): StreamedResponse
    {
        $this->operations->exported($request->user(), 'transaction', $request->validated());

        return $this->downloadCsv('transaksi-admin', [
            'tanggal', 'trx_id', 'ref_id', 'member', 'sku', 'tujuan', 'zona', 'harga', 'modal', 'status', 'sn',
        ], $this->panel->orderRows($request->validated()));
    }

    private function downloadCsv(string $prefix, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $header, ',', '"', '');
            foreach ($rows as $row) {
                // Cegah spreadsheet menjalankan isi kolom sebagai formula.
                fputcsv($stream, array_map(fn ($field) => is_string($field) && preg_match('/^\s*[=+@-]/u', $field) ? "'".$field : $field, $row), ',', '"', '');
            }
            fclose($stream);
        }, $prefix.'-'.now('Asia/Jakarta')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function transaction(Request $request, Transaction $transaction): View
    {
        $request->validate(['retry_only' => ['sometimes', 'boolean']]);

        return view('admin.transaction', $this->panel->order($transaction, $request->boolean('retry_only')));
    }

    public function updateTransaction(ReviewRequest $request, Transaction $transaction, AdminTransactionService $service): RedirectResponse
    {
        $service->handle($request->user(), $transaction, $request->validated('action'), $request->validated('reason'), $request->validated('request_id'));

        return back()->with('notice', 'Tindakan transaksi tercatat.');
    }

    public function deposits(MemberIndexRequest $request): View
    {
        return view('admin.deposits', $this->panel->deposits($request->validated(), $request->user()));
    }

    public function exportDeposits(MemberIndexRequest $request): StreamedResponse
    {
        $this->operations->exported($request->user(), 'deposit', $request->validated());

        return $this->downloadCsv('deposit-admin', [
            'tanggal', 'merchant_ref', 'gateway_ref', 'member', 'email', 'metode', 'nominal', 'biaya',
            'status', 'perlu_tinjauan', 'batas_waktu', 'dibayar',
            ...($request->boolean('breakdown') ? [
                'nominal_input', 'admin', 'potongan', 'potongan_bps', 'total_bayar',
                'biaya_merchant', 'penerimaan_merchant', 'persetujuan_wib', 'kode_unik',
            ] : []),
        ], $this->panel->depositRows($request->validated()));
    }

    public function updateDeposit(ReviewRequest $request, Deposit $deposit, AdminTransactionService $service): RedirectResponse
    {
        $data = $request->validated();
        if ($data['action'] === 'resolve') {
            app(ApprovalService::class)->propose($request->user(), 'deposit.resolve', $deposit->id, [], $data['reason'], $data['request_id'], $data['otp']);

            return back()->with('notice', 'Penutupan tinjauan deposit diajukan. Menunggu persetujuan admin lain.');
        }
        $service->flagDeposit($request->user(), $deposit, $data['reason'], $data['request_id']);

        return back()->with('notice', 'Deposit ditandai untuk ditinjau tanpa perubahan saldo.');
    }

    public function depositActivation(DepositActivationService $service): View
    {
        return view('admin.deposit-activation', $service->status());
    }

    public function updateDepositActivation(DepositActivationRequest $request, DepositActivationService $service): RedirectResponse
    {
        $activate = $request->validated('action') === 'activate';
        $service->set($request->user(), $activate, $request->validated('reason'));

        return back()->with('notice', $activate ? 'Deposit dinyalakan dan tercatat di log audit.' : 'Deposit dimatikan dan tercatat di log audit.');
    }

    public function logRetention(LogRetention $retention): View
    {
        return view('admin.log-retention', ['days' => $retention->days()]);
    }

    public function updateLogRetention(LogRetentionRequest $request, LogRetention $retention): RedirectResponse
    {
        $retention->update($request->user(), $request->validated('days'), $request->validated('reason'));

        return back()->with('notice', 'Retensi log disimpan dan tercatat di log audit.');
    }

    public function products(MemberIndexRequest $request): View|RedirectResponse
    {
        // Alamat lama daftar arsip.
        if ($request->validated('status') === 'archived') {
            return redirect()->route('admin.products.archived', $request->only('q', 'category'));
        }

        return view('admin.products', $this->panel->products($request->validated()));
    }

    public function archivedProducts(MemberIndexRequest $request): View
    {
        return view('admin.products-archived', $this->panel->products(['status' => 'archived'] + $request->validated()));
    }

    public function sellerProducts(MemberIndexRequest $request): View
    {
        return view('admin.products-sellers', $this->panel->products($request->validated()));
    }

    public function sellerMapping(Product $product): View
    {
        return view('admin.product-sellers', $this->panel->product($product));
    }

    public function archiveForm(Product $product): View
    {
        return view('admin.product-archive', $this->panel->product($product));
    }

    public function categories(): View
    {
        return view('admin.categories', $this->panel->categoryList());
    }

    public function product(?Product $product = null): View
    {
        return view('admin.product', $this->panel->product($product));
    }

    public function saveProduct(CatalogRequest $request, AdminCatalog $catalog, ?Product $product = null): RedirectResponse
    {
        $product = $catalog->product($request->user(), $request->validated(), $product);

        return redirect()->route('admin.products.show', $product)->with('notice', 'Produk dan harga disimpan.');
    }

    public function archiveProduct(Request $request, AdminCatalog $catalog, int $id): RedirectResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $catalog->archiveProduct($request->user(), $id, $input['reason']);

        return redirect()->route('admin.products.archived')->with('notice', 'Produk diarsipkan.');
    }

    public function restoreProduct(Request $request, AdminCatalog $catalog, int $id): RedirectResponse
    {
        $catalog->restoreProduct($request->user(), $id);

        return redirect()->route('admin.products.show', $id)->with('notice', 'Produk dipulihkan.');
    }

    public function bulkProducts(MemberIndexRequest $request): View
    {
        return view('admin.products-bulk', $this->panel->bulkProducts($request->validated()) + ['preview' => null, 'input' => []]);
    }

    public function previewBulkProducts(BulkProductRequest $request, AdminBulkCatalog $bulk): View
    {
        $input = $request->safe()->only(['product_ids', 'status', 'markup_type', 'markup_value']);
        $filters = $request->safe()->only(['q', 'category', 'brand', 'batch', 'product']);
        $filters['status'] = $request->validated('filter_status');

        return view('admin.products-bulk', $this->panel->bulkProducts($filters) + [
            'preview' => $bulk->preview($request->user(), $input), 'input' => $input,
        ]);
    }

    public function applyBulkProducts(BulkProductRequest $request, AdminBulkCatalog $bulk): RedirectResponse
    {
        $result = $bulk->apply($request->user(), $request->safe()->except('password'));

        return redirect()->route('admin.products.bulk')->with('notice', $result['applied'].' produk diperbarui dan tercatat di log audit.');
    }

    public function restoreSeller(RestoreSellerRequest $request, AdminCatalog $catalog, Product $product): RedirectResponse
    {
        $catalog->restore($request->user(), $product, (int) $request->validated('log'), $request->validated('reason'), $request->validated('request_id'));

        return back()->with('notice', 'Urutan prioritas seller sebelumnya telah dipulihkan dan dicatat.');
    }

    public function saveSeller(SellerRequest $request, AdminCatalog $catalog, Product $product, ?SupplierProduct $seller = null): RedirectResponse
    {
        $catalog->seller($request->user(), $product, $request->safe()->except('password'), $seller);

        return back()->with('notice', 'Pemetaan seller disimpan.');
    }

    public function saveCategory(CatalogRequest $request, AdminCatalog $catalog, ?Category $category = null): RedirectResponse
    {
        $catalog->category($request->user(), $request->validated(), $category);

        return back()->with('notice', 'Kategori disimpan.');
    }

    public function reconciliation(AdminReconciliationService $service, Request $request): View
    {
        return view('admin.reconciliation', $this->panel->reconcile($service, $request->only('period', 'from', 'until', 'cost_page')));
    }

    public function report(ReconcileRequest $request, AdminReconciliationService $service): RedirectResponse
    {
        $service->record($request->validated('day'), $request->user(), (int) $request->validated('reported'));

        return back()->with('notice', 'Rekonsiliasi diperbarui.');
    }

    public function restoreSpecial(RestoreLevelRequest $request, User $member, MemberLevel $levels): RedirectResponse
    {
        $levels->restore($request->user(), $member, $request->validated('reason'));

        return back()->with('notice', 'Level Spesial dipulihkan. Aksi ini tercatat di log audit.');
    }

    public function settings(): View
    {
        return view('admin.settings', [
            ...$this->operations->settings(),
            'depositTariff' => DepositTariff::current(),
            'depositMethods' => DepositMethods::configured(),
            'activeMethods' => DepositMethods::active(),
        ]);
    }

    public function updateDepositTariff(DepositTariffRequest $request): RedirectResponse
    {
        DepositTariff::configure($request->user(), $request->integer('admin_fee'), $request->validated('deduction_percent'), $request->validated('reason'), $request->boolean('unique_enabled'));

        return back()->with('notice', 'Tarif tersimpan. Tagihan yang sudah terbit tetap memakai rincian semula.');
    }

    public function updateDepositMethods(DepositMethodsRequest $request, DepositMethods $methods): RedirectResponse
    {
        $methods->update($request->user(), $request->validated('methods'));

        return back()->with('notice', 'Metode deposit disimpan dan tercatat di log audit.');
    }

    public function configure(SettingRequest $request): RedirectResponse
    {
        $this->operations->configure($request->user(), $request->safe()->except('password'));

        return back()->with('notice', 'Pengaturan disimpan.');
    }

    public function audit(MemberIndexRequest $request): View
    {
        return view('admin.audit', $this->panel->audit($request->validated()));
    }

    public function inbox(): View
    {
        return view('admin.inbox', $this->panel->inbox());
    }

    public function company(CompanySettingsRequest $request): RedirectResponse
    {
        $this->operations->company($request->user(), $request->validated());

        return back()->with('notice', 'Kontak publik diperbarui.');
    }

    public function moderate(Request $request, string $action, int $id): RedirectResponse
    {
        $this->operations->moderate($request->user(), $action, $id);

        return back()->with('notice', 'Perubahan tersimpan.');
    }
}
