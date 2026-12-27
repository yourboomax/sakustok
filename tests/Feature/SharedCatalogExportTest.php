<?php

namespace Tests\Feature;

use App\Services\H2hException;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SharedCatalog;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SharedCatalogExportTest extends TestCase
{
    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sks-export-'.bin2hex(random_bytes(8));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->dir));
        foreach (['source/bootstrap', 'source/vendor', 'private'] as $name) {
            mkdir($this->dir.'/'.$name, 0700, true);
        }
        $this->file = $this->dir.'/private/prepaid.signed';
        config([
            'h2h.shared_account' => true, 'h2h.shared_catalog' => $this->file,
            'h2h.username' => 'demo-buyer', 'h2h.key' => 'demo-account-key', 'h2h.catalog_key' => null,
        ]);

        // Aplikasi sumber tiruan. Tidak memuat .env, vendor, atau DB toko lain.
        file_put_contents($this->dir.'/source/vendor/autoload.php', <<<'PHP'
<?php
namespace Illuminate\Support\Facades;
class Cache {
    public static function get(string $name): ?array {
        return $name === 'digiflazz:price-list:v2' ? json_decode(file_get_contents('cache.json'), true) : null;
    }
}
PHP);
        file_put_contents($this->dir.'/source/bootstrap/app.php', <<<'PHP'
<?php
function config(string $key) {
    return match ($key) {
        'services.digiflazz.testing' => is_file('testing'),
        'services.digiflazz.username' => 'demo-buyer',
        'services.digiflazz.api_key' => 'demo-account-key',
    };
}
function now() {
    return new class {
        public function getTimestampMs(): int { return (int) file_get_contents('clock'); }
    };
}
return new class {
    public function make(string $name): self { return $this; }
    public function bootstrap(): void {}
};
PHP);
        file_put_contents($this->dir.'/source/clock', (string) now()->getTimestampMs());
    }

    private function export(int $offsetMs = 0, string $target = 'private'): int
    {
        $rows = (new MockDriver)->pricelist();
        $rows[0]['internal_note'] = 'private-field';
        file_put_contents($this->dir.'/source/cache.json', json_encode([
            'fetched_at_ms' => now()->getTimestampMs() + $offsetMs,
            'rows' => $rows,
        ], JSON_THROW_ON_ERROR));
        $process = new Process([
            PHP_BINARY, base_path('scripts/export-omnisaku-catalog.php'), $this->dir.'/'.$target,
        ], $this->dir.'/source');
        $process->run();
        $this->assertStringNotContainsString('demo-account-key', $process->getOutput().$process->getErrorOutput());

        return $process->getExitCode();
    }

    public function test_export_is_private_and_compatible_with_the_reader_and_excludes_unrelated_data(): void
    {
        $this->assertSame(0, $this->export());
        $this->assertSame(0600, fileperms($this->file) & 0777);
        $raw = file_get_contents($this->file);
        $this->assertStringNotContainsString('private-field', $raw);
        $this->assertStringNotContainsString('demo-account-key', $raw);
        $this->assertCount(6, SharedCatalog::read()['rows']);
        $this->assertSame([], glob($this->dir.'/private/.prepaid-*'));

        chmod($this->file, 0644);
        clearstatcache(true, $this->file);
        $this->expectException(H2hException::class);
        SharedCatalog::read();
    }

    public function test_invalid_cache_or_insecure_output_cannot_replace_the_last_good_snapshot(): void
    {
        file_put_contents($this->file, 'previous');
        $this->assertSame(3, $this->export(-301000));
        $this->assertSame(3, $this->export(31000));
        $this->assertSame(2, $this->export(target: 'source'));
        $this->assertFileDoesNotExist($this->dir.'/source/prepaid.signed');
        touch($this->dir.'/source/testing');
        $this->assertSame(3, $this->export());
        unlink($this->dir.'/source/testing');
        chmod($this->dir.'/private', 0755);
        $this->assertSame(2, $this->export());
        $this->assertSame('previous', file_get_contents($this->file));
    }
}
