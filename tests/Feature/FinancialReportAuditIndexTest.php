<?php

namespace Tests\Feature;

use App\Services\FinancialReport;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Petunjuk indeks hanya boleh mengubah cara jurnal audit dibaca, bukan baris yang dibaca laporan. */
class FinancialReportAuditIndexTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'audit_subject_action';

    private const ACTIONS = [
        'transaction.conflict', 'transaction.review_required', 'transaction.success_review', 'transaction.excess_cost_reconciled',
    ];

    private function batchQuery(array $batch): Builder
    {
        return (new ReflectionMethod(FinancialReport::class, 'batchAuditLogs'))->invoke(new FinancialReport, $batch);
    }

    public static function drivers(): array
    {
        return [
            'mysql' => ['mysql', 'from `audit_logs` force index ('.self::INDEX.') where'],
            'mariadb' => ['mariadb', 'from `audit_logs` force index ('.self::INDEX.') where'],
            'sqlite' => ['sqlite', 'from "audit_logs" indexed by '.self::INDEX.' where'],
            'pgsql' => ['pgsql', 'from "audit_logs" where'],
            'sqlsrv' => ['sqlsrv', 'from [audit_logs] where'],
        ];
    }

    /** Hanya menyusun SQL, tanpa sambungan ke server basis data tersebut. */
    #[DataProvider('drivers')]
    public function test_index_hint_follows_the_database_driver(string $driver, string $expected): void
    {
        $default = config('database.default');
        config(['database.default' => $driver]);
        try {
            $sql = $this->batchQuery([1, 2])->toSql();
        } finally {
            config(['database.default' => $default]);
        }

        $this->assertStringContainsString($expected, $sql);
    }

    public function test_report_hints_only_the_batched_audit_query(): void
    {
        $member = DB::table('users')->insertGetId(['name' => 'M', 'email' => 'm@example.test', 'password' => 'x', 'created_at' => now()]);
        $category = DB::table('categories')->insertGetId(['name' => 'Games', 'slug' => 'games', 'type' => 'game']);
        $product = DB::table('products')->insertGetId(['category_id' => $category, 'environment' => 'mock', 'sku' => 'ML86', 'name' => 'ML', 'brand' => 'ML']);
        config(['h2h.driver' => 'mock']);
        DB::table('transactions')->insert(['trx_id' => 'HINT', 'ref_id' => 'HINT', 'user_id' => $member, 'product_id' => $product,
            'sku' => 'ML86', 'environment' => 'mock', 'mode' => 'production', 'status' => 'success', 'destination' => '1',
            'cost' => 20000, 'price' => 25000, 'max_cost' => 19000, 'finalized_at' => now(), 'created_at' => now()]);
        $hinted = [];
        DB::listen(function ($query) use (&$hinted) {
            if (str_contains($query->sql, self::INDEX)) {
                $hinted[] = $query->sql;
            }
        });

        (new FinancialReport)->summary();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            $this->assertSame([], $hinted);

            return;
        }
        $this->assertCount(1, $hinted);
        $this->assertStringContainsString('`subject_id` in', str_replace('"', '`', $hinted[0]));
    }

    public function test_hinted_query_returns_the_same_rows_as_an_unhinted_query(): void
    {
        // Petunjuk menyebut nama indeks. Indeks yang hilang atau berganti nama harus terlihat di sini.
        $this->assertTrue(Schema::hasIndex('audit_logs', self::INDEX));
        $rows = [];
        // Aksi sengaja disisipkan tidak berurutan, ditambah aksi lain, jenis subjek lain dan pesanan di luar batch.
        foreach ([...array_reverse(self::ACTIONS), 'transaction.success_review', 'transaction.webhook_sent'] as $n => $action) {
            foreach (['transaction', 'user'] as $type) {
                foreach ([1, 2, 3] as $subject) {
                    $rows[] = ['subject_type' => $type, 'subject_id' => $subject, 'action' => $action,
                        'after' => json_encode(['n' => $n]), 'created_at' => now()];
                }
            }
        }
        DB::table('audit_logs')->insert($rows);
        $columns = ['id', 'subject_id', 'action', 'after'];

        $hinted = $this->batchQuery([1, 2])->get($columns);
        $plain = DB::table('audit_logs')->where('subject_type', 'transaction')->whereIntegerInRaw('subject_id', [1, 2])
            ->whereIn('action', self::ACTIONS)->orderBy('id')->get($columns);

        $this->assertCount(10, $plain);
        $this->assertEquals($plain->all(), $hinted->sortBy('id')->values()->all());
        // Klasifikasi membaca tinjauan sukses berurutan, jadi urutan per pesanan dan aksi harus tetap menaik.
        foreach ($hinted->groupBy(fn ($row) => $row->subject_id.'|'.$row->action) as $group) {
            $ids = $group->pluck('id')->all();
            $this->assertSame(collect($ids)->sort()->values()->all(), $ids);
        }
    }

    public function test_mysql_plan_reads_the_audit_journal_through_the_index(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Rencana kueri hanya diperiksa pada MySQL atau MariaDB.');
        }
        // Daftar 1000 ID atas jurnal sekecil ini membuat optimizer MySQL 8.0 memilih pemindaian penuh bila tidak dipaksa.
        foreach (array_chunk(range(1, 3000), 500) as $subjects) {
            DB::table('audit_logs')->insert(array_map(fn ($id) => ['subject_type' => 'transaction', 'subject_id' => $id,
                'action' => 'transaction.success_review', 'after' => '{}', 'created_at' => now()], $subjects));
        }
        $query = $this->batchQuery(range(1001, 2000));

        $plan = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings())[0];

        $this->assertSame(self::INDEX, $plan->key);
        $this->assertNotSame('ALL', $plan->type);
    }
}
