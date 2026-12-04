<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        // Run before Laravel's RefreshDatabase trait or manual schema fixtures.
        // Never let an inherited staging environment point destructive tests
        // at a development or deployed database.
        if ($app->configurationIsCached() || !$app->environment('testing')) {
            throw new \RuntimeException('Unsafe test environment. Clear Laravel configuration cache and use APP_ENV=testing.');
        }

        $driver = $app['config']->get('database.default');
        $connection = $app['config']->get('database.connections.'.$driver, []);
        $sqlite = $driver === 'sqlite' && ($connection['database'] ?? null) === ':memory:';
        $loopback = in_array($driver, ['mysql', 'pgsql'], true)
            && in_array($connection['host'] ?? null, ['127.0.0.1', 'localhost'], true)
            && empty($connection['unix_socket']);
        $ci = $loopback && ($connection['database'] ?? null) === 'friendship_on_hotel_test';
        $restart = $loopback && ($connection['database'] ?? null) === 'foh_qa_week_restart'
            && getenv('FOH_QA_LOCAL_WRITES') === 'isolated-fixture'
            && in_array([$driver, (string) ($connection['port'] ?? '')], [['pgsql', '55433'], ['mysql', '53306']], true);
        if (!empty($connection['url']) || !($sqlite || $ci || $restart)) {
            throw new \RuntimeException('Unsafe test database. Use SQLite :memory: or the documented disposable loopback test database; unset DB_URL. No test schema changes were attempted.');
        }

        return $app;
    }
}
