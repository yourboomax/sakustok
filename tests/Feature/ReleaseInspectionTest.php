<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CredentialService;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReleaseInspectionTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        TradingMode::guard();
        $this->root = sys_get_temp_dir().'/sks-inspect-'.bin2hex(random_bytes(10));
        mkdir($this->root, 0700);
        mkdir($this->root.'/app');
        mkdir($this->root.'/build/assets', 0700, true);
        $this->app->useStoragePath($this->root);
        $this->app->usePublicPath($this->root);
        file_put_contents(storage_path('app/deployed-sha.txt'), self::SHA."\n");
        file_put_contents(public_path('build/manifest.json'), json_encode([
            'resources/css/app.css' => ['file' => 'assets/test.css', 'isEntry' => true],
            'resources/js/app.js' => ['file' => 'assets/test.js', 'isEntry' => true, 'css' => ['assets/theme.css']],
            'resources/js/authenticator.js' => ['file' => 'assets/authenticator.js', 'isEntry' => true],
        ]));
        foreach (['test.css', 'test.js', 'theme.css', 'authenticator.js'] as $file) {
            file_put_contents(public_path('build/assets/'.$file), 'fixture');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && realpath(dirname($this->root)) === realpath(sys_get_temp_dir())
            && preg_match('/^sks-inspect-[a-f0-9]{20}$/D', basename($this->root)) && ! is_link($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_inspection_is_local_read_only_and_prints_no_private_values(): void
    {
        $member = User::factory()->create();
        $keys = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $this->makeDeposit(['user_id' => $member->id, 'merchant_ref' => 'private-invoice', 'needs_review' => true]);
        DB::enableQueryLog();
        $code = Artisan::call('h2h:inspect-release', ['sha' => self::SHA]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['checks']['assets']);
        $this->assertTrue($report['checks']['routes']);
        $this->assertTrue($report['checks']['schema']);
        $this->assertSame(1, $report['counts']['production_keys']);
        $this->assertSame(1, $report['counts']['deposits_review']);
        foreach ([$keys['key'], $keys['secret'], $member->email, 'private-invoice', '127.0.0.1', $this->root] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|delete|update|replace|alter|create|drop|truncate)\b/i', $query['query']);
            $this->assertStringNotContainsString('select * from api_credentials', str_replace(['"', chr(96)], '', $query['query']));
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public static function incomplete(): array
    {
        return [['short', 'marker'], ['wrong', 'marker'], ['marker', 'marker'], ['missing', 'assets'],
            ['empty', 'assets'], ['hot', 'assets'], ['manifest', 'assets'], ['migration', 'migrations'],
            ['unknown-migration', 'migrations'], ['mode', 'mode'], ['columns', 'schema'], ['unique', 'schema'],
            ['authenticator', 'assets'], ['import', 'assets'], ['outside', 'assets']];
    }

    public function test_operator_guide_references_commands_and_existing_runbooks(): void
    {
        $guide = file_get_contents(base_path('docs/verifikasi-instalasi.md'));
        foreach (['h2h:inspect-release', 'h2h:check-ledger', 'migrate:status', 'schedule:list'] as $command) {
            $this->assertArrayHasKey($command, Artisan::all());
            $this->assertStringContainsString('php artisan '.$command, $guide);
        }
        preg_match_all('/\[[^]]+\]\(([^)]+)\)/', $guide, $links);
        $this->assertNotEmpty($links[1]);
        foreach ($links[1] as $link) {
            $this->assertFileExists(base_path('docs/'.$link));
        }
    }

    #[DataProvider('incomplete')]
    public function test_incomplete_release_is_reported_without_repair(string $case, string $check): void
    {
        $sha = self::SHA;
        match ($case) {
            'short' => $sha = substr(self::SHA, 0, 7),
            'wrong' => $sha = str_repeat('a', 40),
            'marker' => file_put_contents(storage_path('app/deployed-sha.txt'), self::SHA."\nprivate-marker"),
            'missing' => unlink(public_path('build/assets/theme.css')),
            'authenticator' => unlink(public_path('build/assets/authenticator.js')),
            'empty' => file_put_contents(public_path('build/assets/test.js'), ''),
            'hot' => file_put_contents(public_path('hot'), 'http://localhost'),
            'manifest' => file_put_contents(public_path('build/manifest.json'), '{"private-marker":'),
            'import', 'outside' => file_put_contents(public_path('build/manifest.json'), json_encode([
                'resources/css/app.css' => ['file' => 'assets/test.css', 'isEntry' => true],
                'resources/js/authenticator.js' => ['file' => 'assets/authenticator.js', 'isEntry' => true],
                'resources/js/app.js' => ['file' => 'assets/test.js', 'isEntry' => true,
                    'imports' => $case === 'import' ? ['missing'] : [],
                    'assets' => $case === 'outside' ? ['../app/deployed-sha.txt'] : []],
            ])),
            'columns' => Schema::shouldReceive('hasColumns')->once()->andReturn(false),
            'unique' => $this->missingIndex(),
            'migration' => DB::table('migrations')->where('migration', '2026_12_23_000001_track_supplier_suspensions')->delete(),
            'unknown-migration' => DB::table('migrations')->insert(['migration' => 'other_release', 'batch' => 7]),
            'mode' => DB::table('settings')->where('key', 'trading_mode')->delete(),
        };
        $this->assertSame(1, Artisan::call('h2h:inspect-release', ['sha' => $sha]));
        $output = Artisan::output();
        $this->assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['checks'][$check]);
        $this->assertStringNotContainsString('private-marker', $output);
        if ($case === 'mode') {
            $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function missingIndex(): void
    {
        Schema::shouldReceive('hasColumns')->andReturn(true);
        Schema::shouldReceive('hasIndex')->once()->andReturn(false);
    }
}
