<?php

namespace Tests\Concerns;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Server Omnisaku tiruan menurut kontrak H2H v1. Tanda tangan dan nonce setiap permintaan diperiksa. */
trait FakesOmnisaku
{
    private string $directory;

    /** Lingkungan yang dinyatakan server pada setiap balasan. */
    private string $environment = 'live';

    /** Acak di setiap tes, jadi tidak ada kunci yang tertulis di repositori. */
    private string $secret;

    /** Jawaban atas pemeriksaan saklar: kode penolakan paket fiktif. */
    private string $switch = 'not_available';

    /** @var list<array{endpoint: string, body: array}> Tanpa pemeriksaan saklar dan sidik katalog. */
    private array $calls = [];

    private function prepareKeys(array $change = []): void
    {
        $this->directory = sys_get_temp_dir().'/sks-partner-'.bin2hex(random_bytes(6));
        $this->secret = bin2hex(random_bytes(32));
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(function () {
            array_map('unlink', glob($this->directory.'/*'));
            rmdir($this->directory);
        });
        config(['partners.omnisaku' => ['mode' => 'live', 'directory' => $this->directory, ...$change]]);
        $this->key();
    }

    private function key(array $change = [], string $environment = 'live', int $mode = 0600): void
    {
        $file = $this->directory.'/sakustok-'.$environment.'.json';
        file_put_contents($file, json_encode(['partner' => 'sakustok', 'environment' => $environment, 'key_id' => 'odk_contoh',
            'secret' => $this->secret, 'created_at' => '2026-12-27T11:00:00+07:00', ...$change]));
        chmod($file, $mode);
    }

    /** Balasan berupa [status HTTP, isi] atau null untuk koneksi putus. */
    private function partner(Closure $reply): void
    {
        $nonces = [];
        Http::fake(['https://omnisaku.com/api/partner/v1/h2h/*' => function (Request $request) use ($reply, &$nonces) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            [$time, $nonce] = [$request->header('X-Timestamp')[0], $request->header('X-Nonce')[0]];
            $this->assertSame('POST', $request->method());
            $this->assertSame('sakustok', $request->header('X-Partner')[0]);
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $nonce);
            $this->assertNotContains($nonce, $nonces);
            $nonces[] = $nonce;
            $this->assertSame(hash_hmac('sha256', "sakustok\nPOST\n{$path}\n{$time}\n{$nonce}\n".hash('sha256', $request->body()), $this->secret),
                $request->header('X-Signature')[0]);
            $endpoint = basename($path);
            $body = $request->data();
            if ($endpoint === 'nickname' && $body['variant_id'] === 999999999999) {
                return Http::response(['success' => false, 'code' => $this->switch], $this->switch === 'not_available' ? 422 : 503);
            }
            if ($endpoint !== 'catalog' || $body['per_page'] !== 1) {
                $this->calls[] = compact('endpoint', 'body');
            }
            $answer = $reply($endpoint, $body);
            if ($answer === null) {
                return Http::failedConnection()($request);
            }
            [$status, $data] = $answer;
            if (is_string($data)) {
                return Http::response($data, $status, ['Content-Type' => 'text/html']);
            }

            return Http::response($status < 300 ? ['success' => true, 'environment' => $this->environment, ...$data] : ['success' => false, ...$data], $status);
        }]);
    }

    /** Satu halaman katalog. Sidiknya berubah hanya bila isinya berubah, sama seperti Omnisaku. */
    private function catalog(array $items): array
    {
        return [200, ['data' => $items, 'meta' => ['page' => 1, 'last_page' => 1, 'total' => count($items), 'version' => hash('sha256', json_encode($items))]]];
    }

    private function field(string $name, string $label, ?string $pattern): array
    {
        return ['name' => $name, 'label' => $label, 'required' => true, 'pattern' => $pattern, 'options' => null];
    }

    private function endpoints(): array
    {
        return array_count_values(array_column($this->calls, 'endpoint'));
    }
}
