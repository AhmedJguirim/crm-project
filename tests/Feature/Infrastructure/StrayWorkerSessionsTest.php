<?php

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

function shouldCloseStrayWorkerSessionsFor(string $database, string|false|null $token, bool $migrated): bool
{
    return (new ReflectionMethod(TestCase::class, 'shouldCloseStrayWorkerSessions'))->invoke(null, $database, $token, $migrated);
}

test('the guard decides when stray worker sessions are closed', function (string $database, string|false|null $token, bool $migrated, bool $expected) {
    expect(shouldCloseStrayWorkerSessionsFor($database, $token, $migrated))->toBe($expected);
})->with([
    'first test of a worker' => ['srw-crm-test_test_6', '6', false, true],
    'not the first test' => ['srw-crm-test_test_6', '6', true, false],
    'no parallel token (false)' => ['srw-crm-test_test_6', false, false, false],
    'no parallel token (null)' => ['srw-crm-test_test_6', null, false, false],
    'empty token' => ['srw-crm-test_test_6', '', false, false],
    'the base testing database' => ['srw-crm-test', '6', false, false],
    'the dev database' => ['srw-crm', '6', false, false],
    'a worker suffix without a number' => ['srw-crm-test_test_', '6', false, false],
    'a worker suffix that is not a number' => ['srw-crm-test_test_x', '6', false, false],
    'a name that only ends like a worker database' => ['prod-srw-crm-test_test_6', '6', false, false],
    'a trailing newline' => ["srw-crm-test_test_6\n", '6', false, false],
]);

test('a second session on the test database is terminated and the test session survives', function () {
    config(['database.connections.stray_probe' => config('database.connections.pgsql')]);

    try {
        $pid = (int) DB::connection('stray_probe')->selectOne('select pg_backend_pid() as pid')->pid;

        $terminated = (fn (): int => $this->terminateOtherSessionsOnCurrentDatabase())->call($this);

        DB::select('select pg_stat_clear_snapshot()');

        expect($terminated)->toBeGreaterThanOrEqual(1)
            ->and((int) DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$pid])->n)->toBe(0)
            ->and((int) DB::selectOne('select 1 as ok')->ok)->toBe(1);
    } finally {
        DB::purge('stray_probe');
    }
});

test('a session on another database is left alone', function () {
    config(['database.connections.other_database_probe' => [...config('database.connections.pgsql'), 'database' => 'postgres']]);

    try {
        $pid = (int) DB::connection('other_database_probe')->selectOne('select pg_backend_pid() as pid')->pid;

        (fn (): int => $this->terminateOtherSessionsOnCurrentDatabase())->call($this);

        DB::select('select pg_stat_clear_snapshot()');

        expect((int) DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$pid])->n)->toBe(1);
    } finally {
        DB::purge('other_database_probe');
    }
});

test('a test that is not the first of its worker terminates nothing', function () {
    $database = config('database.connections.pgsql.database');
    $token = $_SERVER['TEST_TOKEN'] ?? null;
    $queries = [];

    config(['database.connections.pgsql.database' => 'srw-crm-test_test_9']);
    $_SERVER['TEST_TOKEN'] = '9';
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        (new ReflectionMethod($this, 'closeStrayWorkerSessions'))->invoke($this);
    } finally {
        config(['database.connections.pgsql.database' => $database]);

        if ($token === null) {
            unset($_SERVER['TEST_TOKEN']);
        } else {
            $_SERVER['TEST_TOKEN'] = $token;
        }
    }

    expect($queries)->toBe([]);
});
