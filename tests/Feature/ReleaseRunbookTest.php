<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReleaseRunbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_runbook_links_and_commands_resolve_and_diagnostics_stay_read_only(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $text = file_get_contents(base_path('docs/runbook-rilis.md'));
        preg_match_all('/\[[^]]+\]\(([^)]+)\)/', $text, $links);
        $this->assertNotEmpty($links[1]);
        foreach ($links[1] as $file) {
            $this->assertFileExists(base_path('docs/'.$file));
        }

        preg_match_all('/^\x60{3}sh\R(.*?)^\x60{3}/ms', $text, $blocks);
        $commands = preg_split('/\R/', trim(implode('', $blocks[1])));
        $this->assertSame([
            'bash deploy/test-release.sh',
            'bash deploy/build-release.sh --out ../paket-uji',
            'php artisan h2h:telegram --status',
            'php artisan tripay:reconcile --review --limit=10',
            'php artisan h2h:prune-logs --dry-run',
        ], $commands);
        $before = DB::table('telegram_ops')->get()->toJson();
        DB::enableQueryLog();
        foreach ($commands as $line) {
            $parts = explode(' ', $line);
            if ($parts[0] === 'bash') {
                $this->assertFileExists(base_path($parts[1]));

                continue;
            }
            $this->assertArrayHasKey($parts[2], Artisan::all());
            $this->artisan(substr($line, strlen('php artisan ')))->assertSuccessful();
        }
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|delete|update|replace|truncate)\b/i', $query['query']);
        }
        $this->assertSame($before, DB::table('telegram_ops')->get()->toJson());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
