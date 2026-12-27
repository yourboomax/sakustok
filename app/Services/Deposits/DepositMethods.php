<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\ActiveAccount;
use App\Services\AdminAudit;
use App\Support\DepositActivation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class DepositMethods
{
    private const PREFIX = 'deposit_method.';

    /** Kode dan nama kanal selalu berasal dari konfigurasi server. */
    public static function configured(): array
    {
        $methods = config('h2h.tripay.methods');

        return is_array($methods) ? array_filter($methods, fn ($label, $code) => is_string($code)
            && $code !== BinancePay::METHOD && filled($code) && preg_match('/[\s\x00-\x20\x7f]/u', $code) === 0
            && is_string($label) && filled($label), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** Hanya untuk tagihan baru. Tagihan lama tetap memakai metode yang tersimpan. */
    public static function active(bool $lock = false): array
    {
        $methods = self::configured();
        $keys = array_map(fn ($code) => self::PREFIX.$code, array_keys($methods));
        $states = DB::table('settings')->whereIn('key', $keys)
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('value', 'key');

        return array_filter($methods, fn ($code) => $states->get(self::PREFIX.$code, 'on') === 'on', ARRAY_FILTER_USE_KEY);
    }

    public static function forMember(User $member): array
    {
        return self::active() + (BinancePay::allowed($member) ? [BinancePay::METHOD => BinancePay::NAME] : []);
    }

    public static function label(string $method): string
    {
        return $method === BinancePay::METHOD ? BinancePay::NAME : (self::configured()[$method] ?? $method);
    }

    public function update(User $actor, array $methods): void
    {
        abort_unless($actor->isAdmin(), 403);
        $codes = array_keys(self::configured());
        Validator::make(['methods' => $methods], [
            'methods' => ['required', Rule::array($codes), 'size:'.count($codes)],
            'methods.*' => ['required', 'string', Rule::in(['on', 'off'])],
        ], [
            'methods' => 'Pilih status untuk setiap metode deposit yang terdaftar.',
            'methods.*' => 'Status metode deposit harus aktif atau nonaktif.',
        ])->validate();

        DB::transaction(function () use ($actor, $codes, $methods) {
            $actor = ActiveAccount::lock($actor->id);
            abort_unless($actor->isAdmin(), 403);
            // Lindungi juga penyimpanan pertama, saat belum ada baris metode untuk dikunci.
            DB::table('settings')->where('key', DepositActivation::SETTING)->lockForUpdate()->first();
            $defaults = $rows = [];
            foreach ($codes as $code) {
                $defaults[] = ['key' => self::PREFIX.$code, 'value' => 'on'];
                $rows[] = ['key' => self::PREFIX.$code, 'value' => $methods[$code]];
            }

            // Saat pengaturan pertama kali disimpan, sediakan baris untuk dikunci juga.
            DB::table('settings')->insertOrIgnore($defaults);
            $before = DB::table('settings')->whereIn('key', array_column($rows, 'key'))
                ->lockForUpdate()->pluck('value', 'key');
            $previous = [];
            foreach ($codes as $code) {
                $previous[$code] = $before->get(self::PREFIX.$code) === 'on' ? 'on' : 'off';
            }

            DB::table('settings')->upsert($rows, ['key'], ['value']);
            AdminAudit::record($actor, 'deposit.methods.updated', 'settings', 0, $previous, $methods);
        }, 3);
    }
}
