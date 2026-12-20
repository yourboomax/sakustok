<?php

use Illuminate\Contracts\Console\Kernel;

// Cadangan produksi sebelum migrasi. Jangan cetak nama pengguna atau sandi ke log.
require getenv('HOME').'/sakustok/vendor/autoload.php';
$app = require getenv('HOME').'/sakustok/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$config = config('database.connections.mysql');
if (($config['database'] ?? null) !== 'omnisaku_sakustok') {
    fwrite(STDERR, "Target DB tidak sesuai.\n");
    exit(2);
}
$directory = getenv('HOME').'/sakustok-backups';
if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
    fwrite(STDERR, "Direktori backup tidak bisa dibuat.\n");
    exit(3);
}
chmod($directory, 0700);
$file = $directory.'/pre-deploy-'.gmdate('Ymd-His').'.sql';
$handle = fopen($file, 'x');
if ($handle === false) {
    fwrite(STDERR, "Berkas backup tidak bisa dibuat.\n");
    exit(4);
}
$command = ['/usr/bin/mysqldump', '--single-transaction', '--quick', '--skip-lock-tables', '--default-character-set=utf8mb4', '--user='.$config['username'], '--host='.$config['host'], '--port='.$config['port'], '--databases', $config['database']];
$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $handle, 2 => ['pipe', 'w']], $pipes, getenv('HOME'), ['MYSQL_PWD' => $config['password'], 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
if (! is_resource($process)) {
    fclose($handle);
    unlink($file);
    fwrite(STDERR, "mysqldump tidak dapat dijalankan.\n");
    exit(5);
}
$error = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$status = proc_close($process);
fflush($handle);
fclose($handle);
chmod($file, 0600);
if ($status !== 0 || filesize($file) < 1024) {
    unlink($file);
    fwrite(STDERR, "Backup gagal (exit code $status).\n");
    exit(6);
}
echo 'backup=berhasil ukuran=', filesize($file), ' sha256=', hash_file('sha256', $file), PHP_EOL;
