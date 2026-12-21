<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Menjaga .env.example tetap sinkron dengan config/: setiap env() di config/ harus
 * terdokumentasi di .env.example, kecuali variabel bawaan framework/kerangka Laravel
 * yang hanya relevan bila driver atau layanan eksternalnya diganti.
 */
class EnvExampleSyncTest extends TestCase
{
    /**
     * Pengecualian eksplisit: kunci bawaan Laravel dan opsi driver/layanan opsional.
     * Variabel milik SakuStok sendiri tidak boleh masuk daftar ini.
     */
    private const EXCLUDED = [
        // Inti aplikasi & autentikasi bawaan Laravel.
        'APP_MAINTENANCE_STORE', 'APP_PREVIOUS_KEYS', 'AUTH_GUARD', 'AUTH_MODEL',
        'AUTH_PASSWORD_BROKER', 'AUTH_PASSWORD_RESET_TOKEN_TABLE', 'AUTH_PASSWORD_TIMEOUT',
        'MYSQL_ATTR_SSL_CA',
        // Cache, antrean, dan sesi.
        'CACHE_PREFIX', 'DB_CACHE_CONNECTION', 'DB_CACHE_LOCK_CONNECTION', 'DB_CACHE_LOCK_TABLE',
        'DB_CACHE_TABLE', 'DB_QUEUE', 'DB_QUEUE_CONNECTION', 'DB_QUEUE_RETRY_AFTER', 'DB_QUEUE_TABLE',
        'DYNAMODB_CACHE_TABLE', 'DYNAMODB_ENDPOINT', 'MEMCACHED_PASSWORD', 'MEMCACHED_PERSISTENT_ID',
        'MEMCACHED_PORT', 'MEMCACHED_USERNAME', 'QUEUE_FAILED_DRIVER', 'SESSION_CONNECTION',
        'SESSION_EXPIRE_ON_CLOSE', 'SESSION_HTTP_ONLY', 'SESSION_PARTITIONED_COOKIE',
        'SESSION_SAME_SITE', 'SESSION_STORE', 'SESSION_TABLE',
        // Koneksi basis data lanjutan.
        'DB_CHARSET', 'DB_COLLATION', 'DB_ENCRYPT', 'DB_FOREIGN_KEYS', 'DB_SOCKET', 'DB_SSLMODE',
        'DB_TRUST_SERVER_CERTIFICATE', 'DB_URL',
        // Antrean dan cache Redis/Beanstalkd/SQS.
        'BEANSTALKD_QUEUE', 'BEANSTALKD_QUEUE_HOST', 'BEANSTALKD_QUEUE_RETRY_AFTER',
        'REDIS_BACKOFF_ALGORITHM', 'REDIS_BACKOFF_BASE', 'REDIS_BACKOFF_CAP', 'REDIS_CACHE_CONNECTION',
        'REDIS_CACHE_DB', 'REDIS_CACHE_LOCK_CONNECTION', 'REDIS_CLUSTER', 'REDIS_DB', 'REDIS_MAX_RETRIES',
        'REDIS_PERSISTENT', 'REDIS_PREFIX', 'REDIS_QUEUE', 'REDIS_QUEUE_CONNECTION',
        'REDIS_QUEUE_RETRY_AFTER', 'REDIS_URL', 'REDIS_USERNAME',
        'SQS_PREFIX', 'SQS_QUEUE', 'SQS_SUFFIX',
        // Penyimpanan, surat, dan log opsional.
        'AWS_ENDPOINT', 'AWS_URL',
        'MAIL_EHLO_DOMAIN', 'MAIL_LOG_CHANNEL', 'MAIL_SENDMAIL_PATH', 'MAIL_URL',
        'LOG_DAILY_DAYS', 'LOG_DEPRECATIONS_TRACE', 'LOG_PAPERTRAIL_HANDLER', 'LOG_SLACK_EMOJI',
        'LOG_SLACK_USERNAME', 'LOG_SLACK_WEBHOOK_URL', 'LOG_STDERR_FORMATTER', 'LOG_SYSLOG_FACILITY',
        'PAPERTRAIL_PORT', 'PAPERTRAIL_URL',
        'POSTMARK_API_KEY', 'POSTMARK_MESSAGE_STREAM_ID', 'RESEND_API_KEY',
        'SLACK_BOT_USER_DEFAULT_CHANNEL', 'SLACK_BOT_USER_OAUTH_TOKEN',
    ];

    public function test_every_config_env_variable_is_documented_in_env_example(): void
    {
        $example = (string) file_get_contents($this->root().'/.env.example');
        $documented = $this->documentedKeys($example);
        $missing = array_values(array_diff($this->configEnvKeys(), $documented, self::EXCLUDED));

        $this->assertSame([], $missing, '.env.example belum memuat variabel berikut: '.implode(', ', $missing));
    }

    /** Tes unit murni tanpa bootstrap aplikasi, jadi akar proyek dihitung dari lokasi berkas ini. */
    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Kunci yang ditulis aktif (`KEY=`) maupun dikomentari (`# KEY=`) dihitung terdokumentasi. */
    private function documentedKeys(string $example): array
    {
        preg_match_all('/^\s*#?\s*([A-Z][A-Z0-9_]*)=/m', $example, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> */
    private function configEnvKeys(): array
    {
        $keys = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root().'/config', \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all("/env\(\s*'([A-Z0-9_]+)'/", (string) file_get_contents($file->getPathname()), $matches);
            $keys = array_merge($keys, $matches[1]);
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }
}
