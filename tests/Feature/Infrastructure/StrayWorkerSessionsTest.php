<?php

use Illuminate\Database\QueryException;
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

function shouldRetrySchemaResetFor(string|int $sqlState, string $database, string|false|null $token, bool $migrated): bool
{
    return (new ReflectionMethod(TestCase::class, 'shouldRetrySchemaReset'))->invoke(null, $sqlState, $database, $token, $migrated);
}

function connectionApplicationNameFor(string|false|null $token, int $pid): string
{
    return (new ReflectionMethod(TestCase::class, 'connectionApplicationName'))->invoke(null, $token, $pid);
}

function schemaResetDeadlockException(): QueryException
{
    $pdo = new PDOException('SQLSTATE[40P01]: Deadlock detected');
    (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, '40P01');

    return new QueryException('pgsql', 'drop table "contacts" cascade', [], $pdo);
}

test('the retry guard allows only a deadlock on the first reset of a worker database', function (string|int $sqlState, string $database, string|false|null $token, bool $migrated, bool $expected) {
    expect(shouldRetrySchemaResetFor($sqlState, $database, $token, $migrated))->toBe($expected);
})->with([
    'first reset of a worker, deadlock' => ['40P01', 'srw-crm-test_test_10', '10', false, true],
    'the reset already done' => ['40P01', 'srw-crm-test_test_10', '10', true, false],
    'a serialization failure' => ['40001', 'srw-crm-test_test_10', '10', false, false],
    'a unique violation' => ['23505', 'srw-crm-test_test_10', '10', false, false],
    'an integer code' => [0, 'srw-crm-test_test_10', '10', false, false],
    'no parallel token' => ['40P01', 'srw-crm-test_test_10', false, false, false],
    'the base testing database' => ['40P01', 'srw-crm-test', '10', false, false],
    'the dev database' => ['40P01', 'srw-crm', '10', false, false],
]);

test('the session tag names the worker and the process', function (string|false|null $token, string $name) {
    expect(connectionApplicationNameFor($token, 4242))->toBe($name);
})->with([
    'a worker token' => ['10', 'crm-tests:w10:pid4242'],
    'an empty token' => ['', 'crm-tests:serial:pid4242'],
    'no parallel run (false)' => [false, 'crm-tests:serial:pid4242'],
    'no parallel run (null)' => [null, 'crm-tests:serial:pid4242'],
]);

test('the test connection carries the session tag', function () {
    $name = DB::selectOne("select current_setting('application_name') as name")->name;

    expect($name)->toBe(config('database.connections.pgsql.application_name'))
        ->and($name)->toMatch('/^crm-tests:(w\d+|serial):pid\d+\z/');
});

test('the snapshot lists another session on the test database with its tag and not the test session', function () {
    config(['database.connections.stray_probe' => [...config('database.connections.pgsql'), 'application_name' => 'crm-tests:probe']]);

    try {
        $pid = (int) DB::connection('stray_probe')->selectOne('select pg_backend_pid() as pid')->pid;
        $ownPid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

        DB::select('select pg_stat_clear_snapshot()');

        $rows = collect((fn (): array => $this->otherSessionsOnCurrentDatabase())->call($this));
        $probe = $rows->firstWhere('pid', $pid);

        expect($probe)->not->toBeNull()
            ->and($probe['application_name'])->toBe('crm-tests:probe')
            ->and($rows->pluck('pid')->all())->not->toContain($ownPid);
    } finally {
        DB::purge('stray_probe');
    }
});

test('a deadlock is recorded as one JSON line per call', function () {
    config(['database.connections.stray_probe' => [...config('database.connections.pgsql'), 'application_name' => 'crm-tests:probe']]);
    $path = tempnam(sys_get_temp_dir(), 'schema-reset-');

    try {
        $pid = (int) DB::connection('stray_probe')->selectOne('select pg_backend_pid() as pid')->pid;
        DB::select('select pg_stat_clear_snapshot()');

        $record = fn () => (fn () => $this->recordSchemaResetDeadlock(schemaResetDeadlockException(), 1, $path))->call($this);
        $record();
        $record();

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $first = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);

        expect($lines)->toHaveCount(2)
            ->and(array_keys($first))->toBe(['at', 'database', 'token', 'pid', 'application_name', 'attempt', 'error', 'sessions'])
            ->and($first['attempt'])->toBe(1)
            ->and($first['database'])->toBe(config('database.connections.pgsql.database'))
            ->and($first['application_name'])->toBe(config('database.connections.pgsql.application_name'))
            ->and($first['pid'])->toBe(getmypid())
            ->and($first['error'])->toStartWith('SQLSTATE[40P01]: Deadlock detected')
            ->and(array_column($first['sessions'], 'pid'))->toContain($pid)
            ->and(json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR))->toHaveKey('sessions');
    } finally {
        DB::purge('stray_probe');
        @unlink($path);
    }
});

test('the recorded error is cut to its first line and 300 characters', function () {
    $path = tempnam(sys_get_temp_dir(), 'schema-reset-');

    try {
        $pdo = new PDOException(str_repeat('x', 400)."\nsecond line");
        $exception = new QueryException('pgsql', 'select 1', [], $pdo);

        (fn () => $this->recordSchemaResetDeadlock($exception, 2, $path))->call($this);

        $line = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        expect(mb_strlen($line['error']))->toBe(300)
            ->and($line['error'])->not->toContain('second line')
            ->and($line['attempt'])->toBe(2);
    } finally {
        @unlink($path);
    }
});

test('the recorded error stops at the first line break', function () {
    $path = tempnam(sys_get_temp_dir(), 'schema-reset-');

    try {
        $exception = new QueryException('pgsql', 'select 1', [], new PDOException("first line\nsecond line"));

        (fn () => $this->recordSchemaResetDeadlock($exception, 1, $path))->call($this);

        $line = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        expect($line['error'])->toStartWith('first line')
            ->and($line['error'])->not->toContain('second line');
    } finally {
        @unlink($path);
    }
});

test('recording a deadlock never throws', function () {
    (fn () => $this->recordSchemaResetDeadlock(schemaResetDeadlockException(), 1, '/nonexistent-dir/x.log'))->call($this);

    expect(file_exists('/nonexistent-dir/x.log'))->toBeFalse();
});
