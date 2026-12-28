<?php

namespace App\Services;

use App\Models\User;
use App\Services\Suppliers\SupplierDriver;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Support\Facades\DB;

class AdminOperations
{
    public function member(User $actor, User $member, array $input): void
    {
        abort_unless($actor->isAdmin() && $member->role === 'member', 403);
        if ($input['action'] === 'adjust') {
            // Koreksi saldo hanya diajukan di sini. Saldo berubah saat admin lain menyetujui.
            app(ApprovalService::class)->propose($actor, 'balance.adjust', $member->id, ['amount' => (int) $input['amount']],
                $input['reason'], $input['request_id'], $input['otp'] ?? null);

            return;
        }
        DB::transaction(function () use ($actor, $member, $input) {
            // Status admin di sesi bisa tertinggal. Kunci akun pelaksana sebelum akun member.
            $actor = ActiveAccount::lock($actor->id);
            abort_unless($actor->isAdmin(), 403);
            $member = User::where('role', 'member')->lockForUpdate()->findOrFail($member->id);
            $before = $member->only('status');
            $member->status = $input['action'] === 'freeze' ? 'frozen' : 'active';
            $member->save();
            AdminAudit::record($actor, 'member.'.$input['action'], 'user', $member->id, $before, [
                'status' => $member->status, 'reason' => $input['reason'],
            ]);
        });
    }

    public function settings(): array
    {
        $values = DB::table('settings')->whereIn('key', ['min_deposit', 'default_margin', 'site_name', 'maintenance_message'])->pluck('value', 'key');

        return [
            'min_deposit' => (int) ($values['min_deposit'] ?? config('h2h.tripay.minimum')),
            'default_margin' => app(ImportAllCatalogOffers::class)->parseDefaultMargin($values->get('default_margin', 500)),
            'site_name' => $values->get('site_name'),
            'maintenance_message' => $values->get('maintenance_message'),
        ];
    }

    public function maintenance(): ?string
    {
        $message = DB::table('settings')->where('key', 'maintenance_message')->value('value');

        return filled($message) ? $message : null;
    }

    public function configure(User $actor, array $values): void
    {
        $values['default_margin'] = app(ImportAllCatalogOffers::class)->parseDefaultMargin($values['default_margin'] ?? null)
            ?? throw new H2hException('23', 'Margin awal tidak valid.');

        DB::transaction(function () use ($actor, $values) {
            AdminAudit::authorize($actor);
            $before = $this->settings();
            foreach (array_keys($before) as $key) {
                // Nama situs dan pesan pemeliharaan kosong berarti hapus (kembali ke bawaan / nonaktif).
                if (in_array($key, ['site_name', 'maintenance_message'], true) && blank($values[$key] ?? null)) {
                    DB::table('settings')->where('key', $key)->delete();

                    continue;
                }
                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $values[$key]]);
            }
            AdminAudit::record($actor, 'settings.updated', 'settings', 0, $before, $this->settings());
        });
    }

    public function company(User $actor, array $input): void
    {
        DB::transaction(function () use ($actor, $input) {
            AdminAudit::authorize($actor);
            $keys = array_keys(array_intersect_key(CompanyService::CONTACT_RULES, $input));
            $before = DB::table('settings')->whereIn('key', $keys)->pluck('value', 'key')->all();
            $after = [];
            foreach ($keys as $key) {
                if (filled($input[$key] ?? null)) {
                    $after[$key] = $input[$key];
                    DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $input[$key]]);
                } else {
                    DB::table('settings')->where('key', $key)->delete();
                }
            }
            AdminAudit::record($actor, 'company.updated', 'settings', 0, $before, $after);
        });
    }

    public function moderate(User $actor, string $action, int $id): void
    {
        DB::transaction(function () use ($actor, $action, $id) {
            AdminAudit::authorize($actor);
            [$table, $values] = match ($action) {
                'handled' => ['contact_messages', ['handled_at' => now()]],
                'publish', 'hide' => ['testimonials', ['published' => $action === 'publish']],
                'unsubscribe' => ['newsletter_subscribers', []],
            };
            $query = DB::table($table)->where('id', $id);
            $record = $query->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($action === 'unsubscribe') {
                $query->delete();
            } else {
                $query->update([...$values, 'updated_at' => now()]);
            }
            AdminAudit::record($actor, 'company.'.$action, $table, $id, array_intersect_key((array) $record, $values), $values);
        });
    }

    public function refresh(User $actor, SupplierDriver $driver): void
    {
        if (SupplierRegistry::primary() === SupplierRegistry::OMNISAKU) {
            throw new H2hException('22', 'Omnisaku tidak memakai saldo deposit SakuStok.');
        }
        if (! TradingMode::ordersEnabled()) {
            throw new H2hException('99', 'Saldo pemasok belum terhubung.', 503);
        }
        $mode = TradingMode::guard();
        $balance = $driver->balance();
        if ($balance === null) {
            throw new H2hException('99', 'Saldo tidak dapat diverifikasi. Nilai terakhir tidak berubah.', 503);
        }
        DB::transaction(function () use ($actor, $balance, $mode) {
            AdminAudit::authorize($actor);
            $snapshot = ['amount' => $balance, 'as_of' => now('Asia/Jakarta')->format('d/m/Y H:i'), 'environment' => $mode];
            DB::table('settings')->updateOrInsert(['key' => 'supplier_balance'], ['value' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            AdminAudit::record($actor, 'supplier.balance', 'supplier', 0, [], $snapshot);
        });
    }
}
