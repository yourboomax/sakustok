<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReleaseArchiveTest extends TestCase
{
    public function test_release_archive_is_deterministic_and_validates_paths(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Pengujian GNU tar dijalankan di Linux CI atau bash tests/deploy-archive-test.sh.');
        }

        $process = new Process(['bash', base_path('tests/deploy-archive-test.sh')], base_path());
        $process->setTimeout(120)->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput()."\n".$process->getErrorOutput());
        $this->assertStringContainsString('Determinisme inner', $process->getOutput());
        $this->assertStringContainsString('ditolak', $process->getOutput());
    }
}
