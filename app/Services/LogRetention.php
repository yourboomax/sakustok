<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class LogRetention
{
    // Daftar tertutup. audit_logs dan balance_mutations disimpan permanen.
    public const DEFAULTS = [
        'api_logs' => 90,
        'security_events' => 180,
        'catalog_syncs' => 180,
        'catalog_changes' => 30,
        'webhook_deliveries' => 90,
        'failed_jobs' => 30,
    ];

    private const KEY = 'log_retention_days';

    public static function rules(): array
    {
        $tables = implode(',', array_keys(self::DEFAULTS));

        return [
            'days' => ['required', 'array:'.$tables, 'required_array_keys:'.$tables],
            'days.*' => ['required', 'integer', 'min:7', 'max:365000'],
        ];
    }

    public function days(bool $lock = false): array
    {
        $value = DB::table('settings')->where('key', self::KEY)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->value('value');
        if ($value === null) {
            return self::DEFAULTS;
        }
        $days = json_decode($value, true);
        if (! is_array($days)) {
            throw ValidationException::withMessages(['days' => 'Format pengaturan retensi log tidak valid.']);
        }

        // Baca pengaturan yang disimpan sebelum riwayat harga diperkenalkan.
        return $days + ['catalog_changes' => self::DEFAULTS['catalog_changes']];
    }

    private function validated(array $days): array
    {
        Validator::make(['days' => $days], self::rules())->validate();

        return array_map('intval', $days);
    }

    public function update(User $actor, array $days, string $reason): void
    {
        abort_unless($actor->isAdmin(), 403);
        $days = $this->validated($days);

        DB::transaction(function () use ($actor, $days, $reason) {
            AdminAudit::authorize($actor);
            $before = $this->days(lock: true);
            DB::table('settings')->updateOrInsert(['key' => self::KEY], [
                'value' => json_encode($days, JSON_THROW_ON_ERROR),
            ]);
            AdminAudit::record($actor, 'log_retention.updated', 'settings', 0, $before, [...$days, 'reason' => $reason]);
        });
    }

    public function prune(array $overrides, bool $dryRun): array
    {
        // Validasi semua batas sebelum DELETE pertama, termasuk konfigurasi dari basis data.
        $days = $this->validated(array_replace($this->days(), $overrides));
        $now = now()->toImmutable();
        $results = [];
        foreach (array_keys(self::DEFAULTS) as $table) {
            $column = match ($table) {
                'failed_jobs' => 'failed_at',
                'webhook_deliveries' => 'delivered_at',
                default => 'created_at',
            };
            $query = DB::table($table)->where($column, '<', $now->subDays($days[$table]));
            if ($table === 'webhook_deliveries') {
                $query->whereNull('next_retry_at')->whereNull('claim_token');
            }
            if ($table === 'catalog_syncs') {
                // Versi penawaran yang masih dipakai harus tetap ada (foreign key).
                $query->whereNotExists(fn (Builder $offers) => $offers->selectRaw('1')
                    ->from('catalog_offers')->whereColumn('catalog_sync_id', 'catalog_syncs.id'));
            }
            $candidates = clone $query;
            if ($table === 'webhook_deliveries') {
                $results[] = [$table, $days[$table], $this->pruneEvents($query, $now->subDays($days[$table])->toDateTimeString(), $dryRun)];

                continue;
            }
            $results[] = [$table, $days[$table], $dryRun ? $candidates->count() : $this->deleteBatches($candidates, $query)];
        }

        return $results;
    }

    private function pruneEvents(Builder $query, string $cutoff, bool $dryRun): int
    {
        $total = 0;
        $query->select('transaction_id')->distinct()->chunkById(200, function ($orders) use (&$total, $cutoff, $dryRun) {
            foreach ($orders as $order) {
                $prune = function () use ($order, $cutoff, $dryRun) {
                    $query = DB::table('webhook_deliveries')->where('transaction_id', $order->transaction_id);
                    $rows = (clone $query)->orderBy('attempt')->lockForUpdate()->get();
                    $count = 0;
                    if ($rows->contains(fn ($row) => $row->event_id === null && ($row->next_retry_at || $row->claim_token))) {
                        return 0;
                    }
                    $first = $rows->sortBy('id')->whereNotNull('event_id')->first()?->event_id;
                    foreach ($rows->groupBy(fn ($row) => $row->event_id ?? $first ?? 'legacy') as $event) {
                        if (! $event->contains(fn ($row) => $row->delivered_at !== null)
                            || $event->contains(fn ($row) => $row->next_retry_at || $row->claim_token
                                || $row->delivered_at >= $cutoff || $row->outcome === 'snapshot_invalid')) {
                            continue;
                        }
                        $count += $dryRun ? $event->count() : (clone $query)->whereIntegerInRaw('id', $event->pluck('id'))->delete();
                    }

                    return $count;
                };
                $total += $dryRun ? $prune() : DB::transaction($prune, 3);
            }
        }, 'transaction_id');

        return $total;
    }

    private function deleteBatches(Builder $candidates, Builder $query): int
    {
        $deleted = 0;
        $candidates->select('id')->chunkById(1000, function ($rows) use ($query, &$deleted) {
            // Periksa kembali syarat saat menghapus jika status berubah setelah SELECT.
            $deleted += (clone $query)->whereIntegerInRaw('id', $rows->pluck('id'))->delete();
        });

        return $deleted;
    }
}
