<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$connection = config('database.default');
$database = config('database.connections.'.$connection);
if (PHP_SAPI !== 'cli-server'
    || ! $app->environment('testing')
    || getenv('FOH_QA_WEEK_HTTP_RECOVERY') !== '1'
    || getenv('FOH_QA_LOCAL_WRITES') !== 'isolated-fixture'
    || ($database['host'] ?? null) !== '127.0.0.1'
    || ($database['database'] ?? null) !== 'foh_qa_week_restart'
    || ! empty($database['url'])
    || ! empty($database['unix_socket'])
    || ! in_array([$connection, (string) ($database['port'] ?? '')], [['pgsql', '55433'], ['mysql', '53306']], true)) {
    http_response_code(503);
    exit;
}

$instant = getenv('FOH_QA_WEEK_HTTP_INSTANT');
if (! in_array($instant, ['2026-12-06T10:00:00+08:00', '2026-12-06T10:02:00+08:00'], true)) {
    http_response_code(503);
    exit;
}

Carbon::setTestNow(new DateTimeImmutable($instant));
config([
    'financial_accounting.simplified_cashier_mode' => true,
    'financial_accounting.enable_verified_settlement' => true,
    'financial_accounting.enable_live_folio_tax' => false,
]);
$app->handleRequest(Request::capture());
