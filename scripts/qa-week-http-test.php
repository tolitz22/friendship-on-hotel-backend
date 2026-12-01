<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.default');
$database = config('database.connections.'.$connection);
if (PHP_SAPI !== 'cli'
    || ! $app->environment('testing')
    || getenv('FOH_QA_WEEK_HTTP_RECOVERY') !== '1'
    || getenv('FOH_QA_LOCAL_WRITES') !== 'isolated-fixture'
    || ($database['host'] ?? null) !== '127.0.0.1'
    || ($database['database'] ?? null) !== 'foh_qa_week_restart'
    || ! empty($database['url'])
    || ! empty($database['unix_socket'])
    || ! in_array([$connection, (string) ($database['port'] ?? '')], [['pgsql', '55433'], ['mysql', '53306']], true)) {
    fwrite(STDERR, "Use the disposable loopback QA database foh_qa_week_restart and explicit local write opt-in.\n");
    exit(1);
}

chdir(dirname(__DIR__));
passthru(escapeshellarg(PHP_BINARY).' artisan test tests/Feature/SevenBusinessDayClosingTest.php --compact', $status);
exit($status);
