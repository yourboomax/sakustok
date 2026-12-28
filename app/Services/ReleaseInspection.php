<?php

namespace App\Services;

use App\Http\Middleware\AuthenticateH2h;
use App\Services\Deposits\DepositMethods;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ReleaseInspection
{
    /** Pemeriksaan struktur dan inventaris lokal saja. Tidak memberi izin aktivasi. */
    public function inspect(string $sha): array
    {
        $checks = [];
        foreach ([
            'marker' => fn () => $this->marker($sha),
            'assets' => fn () => $this->assets(),
            'routes' => fn () => $this->routes(),
            'migrations' => fn () => $this->migrations(),
            'schema' => fn () => $this->schema(),
            'mode' => fn () => DB::table('settings')->where('key', 'trading_mode')->value('value') === TradingMode::current()
                && ! (app()->isProduction() && TradingMode::current() === 'mock'),
        ] as $name => $check) {
            try {
                $checks[$name] = $check();
            } catch (Throwable) {
                // Jangan keluarkan pesan exception, jalur internal, konfigurasi atau kueri.
                $checks[$name] = false;
            }
        }

        try {
            $counts = $this->counts();
        } catch (Throwable) {
            $counts = null;
        }

        return [
            'php' => PHP_VERSION, 'laravel' => app()->version(),
            'config_cached' => app()->configurationIsCached(), 'routes_cached' => app()->routesAreCached(),
            'checks' => $checks, 'counts' => $counts,
        ];
    }

    private function marker(string $sha): bool
    {
        $path = storage_path('app/deployed-sha.txt');

        return preg_match('/\A[0-9a-f]{40}\z/', $sha) && ! is_link($path) && is_file($path)
            && in_array(file_get_contents($path, false, null, 0, 43), [$sha, $sha."\n", $sha."\r\n"], true);
    }

    private function assets(): bool
    {
        $root = public_path('build');
        $manifest = $root.'/manifest.json';
        if (file_exists(public_path('hot')) || is_link(public_path('hot')) || is_link($root) || is_link($manifest) || ! is_file($manifest)) {
            return false;
        }
        $entries = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        foreach (['resources/css/app.css' => '.css', 'resources/js/app.js' => '.js',
            'resources/js/authenticator.js' => '.js'] as $key => $extension) {
            if (($entries[$key]['isEntry'] ?? false) !== true || ! str_ends_with($entries[$key]['file'] ?? '', $extension)) {
                return false;
            }
        }
        foreach ($entries as $entry) {
            foreach ([...($entry['imports'] ?? []), ...($entry['dynamicImports'] ?? [])] as $import) {
                if (! isset($entries[$import])) {
                    return false;
                }
            }
            foreach ([$entry['file'] ?? '', ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $file) {
                if (! is_string($file) || ! preg_match('~\A(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\z~', $file)) {
                    return false;
                }
                $path = $root.'/'.$file;
                if (is_link($path) || ! is_file($path) || ! is_readable($path) || ! filesize($path)
                    || ! str_starts_with(realpath($path), realpath($root).DIRECTORY_SEPARATOR)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function routes(): bool
    {
        $routes = Route::getRoutes();
        foreach (['/up' => null, '/login' => 'login', '/docs' => 'docs', '/faq' => 'company.page',
            '/kontak' => 'company.page', '/status' => 'status', '/register' => 'register'] as $path => $name) {
            $route = $routes->match(Request::create($path));
            if ($name === null ? $route->uri() !== 'up' : $route->getName() !== $name) {
                return false;
            }
        }
        foreach (['tripay', 'digiflazz'] as $provider) {
            $uri = 'api/callbacks/'.$provider;
            if ($routes->match(Request::create('/'.$uri, 'POST'))->uri() !== $uri) {
                return false;
            }
        }
        foreach (['balance' => 'GET', 'products' => 'GET', 'services' => 'GET', 'products/probe' => 'GET', 'categories' => 'GET', 'check-id' => 'POST',
            'transactions' => 'POST', 'transactions/probe' => 'GET', 'transactions/search' => 'POST', 'transactions/delivery' => 'POST',
            'mutations/search' => 'POST'] as $path => $method) {
            $route = $routes->match(Request::create('/api/v1/'.$path, $method));
            if (! in_array(AuthenticateH2h::class, $route->middleware(), true)) {
                return false;
            }
        }

        return true;
    }

    private function migrations(): bool
    {
        $files = glob(database_path('migrations/*.php'));
        $expected = array_map(fn ($file) => basename($file, '.php'), $files);
        $applied = DB::table(config('database.migrations.table', 'migrations'))->pluck('migration')->all();
        sort($expected);
        sort($applied);

        return $expected !== [] && $expected === $applied;
    }

    private function schema(): bool
    {
        foreach ([
            'products' => ['service', 'min_qty', 'max_qty', 'extra_input', 'description', 'process_estimate', 'notes', 'deleted_at', 'resume_on_sync'],
            'deposits' => ['manual_submitted_at', 'manual_proof', 'manual_proof_hash', 'manual_receipt_hash', 'manual_approval_id', 'unique_code', 'reserved_total', 'payment_data', 'quote_id', 'terms_accepted_at', 'admin_fee', 'deduction_bps', 'deduction', 'merchant_fee', 'invoice_mac', 'checked_at', 'check_count', 'check_result', 'needs_review'],
            'transactions' => ['quantity', 'extra_data', 'service_snapshot', 'delivered_quantity', 'refunded_amount', 'refunded_cost', 'send_token', 'buyer_hash', 'needs_review', 'max_cost'],
            'api_credentials' => ['revoked_at', 'revoked_reason'],
            'balance_mutations' => ['amount', 'balance_after'],
            'member_transfers' => ['sender_id', 'recipient_id', 'kind', 'amount', 'status', 'expires_at', 'source_mac'],
            'users' => ['partner_code', 'security_pin_hash', 'low_balance_threshold'],
            'member_tickets' => ['user_id', 'status', 'transaction_id', 'deposit_id', 'subject', 'topic'],
            'ticket_replies' => ['ticket_id', 'actor_id', 'by_admin', 'body'],
        ] as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                return false;
            }
        }
        foreach ([
            ['member_tickets', ['user_id', 'request_id']], ['ticket_replies', ['actor_id', 'request_id']],
            ['member_transfers', ['sender_id', 'request_id']], ['member_transfers', ['code_hash']],
            ['reseller_links', ['member_id']], ['users', ['partner_code']],
            ['balances', ['user_id']], ['transactions', ['user_id', 'ref_id']],
            ['balance_mutations', ['reference_type', 'reference_id', 'type']],
            ['deposits', ['manual_proof_hash']], ['deposits', ['manual_receipt_hash']], ['deposits', ['manual_approval_id']],
            ['deposits', ['merchant_ref']], ['deposits', ['gateway_ref']], ['deposits', ['quote_id']], ['deposits', ['reserved_total', 'method', 'environment']],
            ['api_credentials', ['api_key_hash']], ['api_credentials', ['user_id', 'mode']],
        ] as [$table, $columns]) {
            if (! Schema::hasIndex($table, $columns, 'unique')) {
                return false;
            }
        }
        $connection = DB::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $engines = array_column(Schema::getTables($connection->getDatabaseName()), 'engine', 'name');
            foreach (['users', 'settings', 'api_credentials', 'products', 'product_prices', 'supplier_products',
                'transactions', 'transaction_attempts', 'balances', 'balance_mutations', 'deposits', 'member_transfers', 'reseller_links',
                'member_tickets', 'ticket_replies'] as $table) {
                if (strtolower($engines[$connection->getTablePrefix().$table] ?? '') !== 'innodb') {
                    return false;
                }
            }
        }

        return true;
    }

    private function counts(): array
    {
        $mode = TradingMode::current();
        $orders = DB::table('transactions')->where('mode', 'production')->where('environment', $mode);
        $deposits = DB::table('deposits')->where('environment', $mode);
        $products = DB::table('products')->where('environment', $mode)->whereNull('deleted_at');

        return [
            'products' => (clone $products)->count(),
            'active_products' => (clone $products)->where('status', 'active')->count(),
            'resume_on_sync' => (clone $products)->where('resume_on_sync', true)->count(),
            'production_keys' => DB::table('api_credentials')->where('mode', 'production')->whereNull('revoked_at')->count(),
            'orders_review' => (clone $orders)->where('needs_review', true)->count(),
            'pending_over_15m' => SupplierRegistry::overdue(clone $orders)->count(),
            'pending_claims' => (clone $orders)->where('status', 'pending')->whereNotNull('send_token')->count(),
            'deposits_review' => (clone $deposits)->where('needs_review', true)->count(),
            'unpaid_overdue' => (clone $deposits)->where('status', 'unpaid')->whereNull('manual_submitted_at')->where('expired_at', '<=', now())->count(),
            'active_methods' => count(DepositMethods::active()),
            'failed_jobs_24h' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
            'jobs_over_10m' => DB::table('jobs')->where('available_at', '<', now()->subMinutes(10)->timestamp)->count(),
            'webhooks_overdue' => DB::table('webhook_deliveries')->whereNull('delivered_at')->where('next_retry_at', '<', now()->subMinute())->count(),
        ];
    }
}
