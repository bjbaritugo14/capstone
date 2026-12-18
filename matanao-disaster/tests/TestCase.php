<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        $sqlite = config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:';
        $mysql = config('database.default') === 'mysql'
            && getenv('MATANAO_MYSQL_TESTS') === '1'
            && preg_match('/\Aproject_db_tests_[0-9]+\z/', config('database.connections.mysql.database'))
            && config('database.connections.mysql.host') === '127.0.0.1'
            && ! config('database.connections.mysql.url');
        if (! $app->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new RuntimeException(
                'Use in-memory SQLite or an explicitly selected disposable local MySQL test database.'
            );
        }
        if ($mysql && ! RefreshDatabaseState::$migrated
            && $app['db']->connection()->getSchemaBuilder()->getTables(config('database.connections.mysql.database')) !== []) {
            throw new RuntimeException('The MySQL test database must be empty.');
        }

        return $app;
    }
}
