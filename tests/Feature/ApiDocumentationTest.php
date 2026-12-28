<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ApiDocumentationTest extends TestCase
{
    use RefreshDatabase;

    private array $spec;

    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $this->keys = app(CredentialService::class)->issue(User::factory()->create(), 'sandbox', [], null);
    }

    public function test_social_guide_and_footer_link_to_an_extensionless_openapi_download(): void
    {
        $url = url('/docs/openapi');
        $this->assertSame($url, route('docs.openapi'));
        foreach (['/docs/social', '/'] as $page) {
            $this->withoutVite()->get($page)->assertOk()
                ->assertSee('href="'.$url.'"', false)
                ->assertDontSee('href="'.$url.'.yaml"', false);
        }
        foreach (['/docs/openapi', '/docs/openapi.yaml'] as $path) {
            $download = $this->get($path)->assertOk()->assertDownload('openapi.yaml')->assertHeader('Content-Type', 'application/yaml');
            $this->assertSame(base_path('docs/openapi.yaml'), $download->baseResponse->getFile()->getRealPath());
        }
    }

    public function test_public_guide_and_download_match_the_registered_api(): void
    {
        $guide = $this->withoutVite()->get('/docs')->assertOk()
            ->assertSee(['PHP', 'cURL', 'Node.js', 'Python', 'X-SakuStok-Event-Id', '1, 5, 15, 60, 360, 360, 360',
                'lintas mode', 'ETag', 'If-None-Match', 'HTTP 304', route('docs.openapi')])
            ->assertDontSee([$this->keys['key'], $this->keys['secret']]);
        $download = $this->get(route('docs.openapi'))->assertOk()->assertDownload('openapi.yaml');
        $this->assertSame($this->spec, Yaml::parse(file_get_contents($download->baseResponse->getFile()->getPathname())));
        $this->assertSame('3.0.3', $this->spec['openapi']);
        $this->assertSame('/api/v1', $this->spec['servers'][0]['url']);
        $this->assertCount(11, $this->spec['paths']);
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/')) {
                $routes[] = $route->methods()[0].' '.substr($route->uri(), strlen('api/v1'));
            }
        }
        $documented = [];
        foreach ($this->spec['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $documented[] = strtoupper($method).' '.$path;
                $this->assertArrayHasKey('schema', $operation['responses'][200]['content']['application/json']);
                foreach ($operation['responses'] as $status => $response) {
                    if ($status !== 304) {
                        $this->assertArrayHasKey('schema', $this->resolve($response)['content']['application/json']);
                    }
                }
            }
        }
        $this->assertEqualsCanonicalizing($routes, $documented);
        $guide->assertSee($documented);
        foreach (['00', '10', '11', '12', '13', '20', '21', '22', '23', '24', '25', '29', '30', '99'] as $code) {
            $guide->assertSee('>'.$code.'</th>', false);
        }
    }

    public function test_examples_use_real_sandbox_requests_and_responses(): void
    {
        $this->seed();
        $html = $this->withoutVite()->get('/docs')->assertOk()->getContent();
        foreach (['request', 'response'] as $type) {
            preg_match_all('/<code data-'.$type.'="([^"]+)">([^<]+)<\/code>/', $html, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $key, $json]) {
                $examples[$type][$key] = json_decode(html_entity_decode($json), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        $this->assertCount(11, $examples['response']);
        $this->assertCount(5, $examples['request']);
        foreach ($examples['response'] as $endpoint => $expected) {
            [$method, $path] = explode(' ', $endpoint);
            $operation = $this->spec['paths'][str_replace(['/ORDER-001', '/DEV-SUCCESS'], ['/{ref_id}', '/{sku}'], $path)][strtolower($method)];
            $request = $examples['request'][$endpoint] ?? null;
            if ($method === 'POST') {
                $this->assertSchema($operation['requestBody']['content']['application/json']['schema'], $request);
            }
            if ($method === 'GET' && str_starts_with($path, '/transactions/')) {
                app(TransactionProcessor::class)->process(Transaction::sole()->id);
            }
            $response = $this->api($path, $request)->assertOk();
            $actual = $response->json();
            $schema = $operation['responses'][200]['content']['application/json']['schema'];
            $this->assertSchema($schema, $actual);
            $this->assertSchema($schema, $expected);
            if ($path === '/products') {
                $response->assertHeader('ETag');
                $this->api($path, null, ['HTTP_IF_NONE_MATCH' => $response->headers->get('ETag')])->assertStatus(304)->assertContent('');
                $this->assertSame(count($actual['data']), $actual['meta']['count']);
                // The guide illustrates a catalog containing only DEV-SUCCESS.
                $actual['data'] = [collect($actual['data'])->firstWhere('sku', 'DEV-SUCCESS')];
                $actual['meta']['count'] = 1;
            }
            if (str_starts_with($path, '/transactions')) {
                $prefix = array_is_list($expected['data']) ? 'data.0.' : 'data.';
                foreach (['trx_id', 'created_at', 'sn'] as $dynamic) {
                    if (! data_get($expected, rtrim($prefix, '.')) || ! array_key_exists($dynamic, data_get($expected, rtrim($prefix, '.')))) {
                        continue;
                    }
                    $this->assertSame(gettype(data_get($expected, $prefix.$dynamic)), gettype(data_get($actual, $prefix.$dynamic)));
                    data_set($actual, $prefix.$dynamic, data_get($expected, $prefix.$dynamic));
                }
            }
            $this->assertSame($expected, $actual);
        }
        preg_match('/<code data-webhook>([^<]+)<\/code>/', $html, $match);
        $payload = json_decode(html_entity_decode($match[1]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['data' => $examples['response']['GET /transactions/ORDER-001']['data']], $payload);
        $this->assertSchema($this->spec['components']['schemas']['Webhook'], $payload);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_documented_failure_and_error_envelopes_are_distinct(): void
    {
        $this->seed();
        $order = ['ref_id' => 'ORDER-FAIL', 'sku' => 'DEV-FAILED', 'destination' => '0012345'];
        $this->api('/transactions', $order)->assertOk();
        $id = Transaction::sole()->id;
        $processor = app(TransactionProcessor::class);
        $processor->process($id);
        $processor->process($id); // Confirm there are no remaining sellers.
        $failed = $this->api('/transactions', $order)->assertOk()->assertJsonPath('code', '30')
            ->assertJsonPath('success', false)->assertJsonPath('data.status', 'failed')->assertJsonMissingPath('message');
        $this->assertSchema($this->spec['components']['schemas']['Order'], $failed->json());
        foreach ([
            [$this->api('/transactions/missing'), 404, '25'],
            [$this->api('/transactions', [...$order, 'destination' => '12345']), 409, '24'],
            [$this->api('/check-id', []), 422, '23'],
            [$this->api('/balance', null, ['HTTP_X_SIGNATURE' => 'invalid']), 401, '10'],
        ] as [$response, $http, $code]) {
            $response->assertStatus($http)->assertJsonPath('code', $code)->assertJsonMissingPath('data');
            $this->assertSchema($this->spec['components']['schemas']['Error'], $response->json());
        }
    }

    private function api(string $path, ?array $request = null, array $headers = []): TestResponse
    {
        $raw = $request === null ? '' : json_encode($request, JSON_THROW_ON_ERROR);
        $time = (string) now()->timestamp;

        return $this->call($request === null ? 'GET' : 'POST', '/api/v1'.$path, [], [], [], [
            'HTTP_X_API_KEY' => $this->keys['key'], 'HTTP_X_TIMESTAMP' => $time,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $this->keys['secret']),
            'CONTENT_TYPE' => 'application/json', ...$headers,
        ], $raw);
    }

    private function resolve(array $schema): array
    {
        return isset($schema['$ref']) ? data_get($this->spec, str_replace('/', '.', substr($schema['$ref'], 2))) : $schema;
    }

    // Check the shape and enums used by this contract against decoded JSON.
    private function assertSchema(array $schema, mixed $value): void
    {
        $schema = $this->resolve($schema);
        if ($value === null && ($schema['nullable'] ?? false)) {
            return;
        }
        if (isset($schema['allOf'])) {
            foreach ($schema['allOf'] as $part) {
                $this->assertSchema($part, $value);
            }

            return;
        }
        $this->assertSame($schema['type'], is_array($value) && ! array_is_list($value) ? 'object' : gettype($value));
        if (isset($schema['enum'])) {
            $this->assertContains($value, $schema['enum']);
        }
        foreach ($schema['required'] ?? [] as $key) {
            $this->assertArrayHasKey($key, $value);
        }
        foreach ($schema['properties'] ?? [] as $key => $child) {
            if (array_key_exists($key, $value)) {
                $this->assertSchema($child, $value[$key]);
            }
        }
        if (isset($schema['items'])) {
            foreach ($value as $item) {
                $this->assertSchema($schema['items'], $item);
            }
        }
    }
}
