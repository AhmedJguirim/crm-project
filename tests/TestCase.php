<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\ParallelTesting;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

abstract class TestCase extends BaseTestCase
{
    public const string TESTING_DATABASE = 'srw-crm-test';

    public const string NO_VITE_HOT_FILE = '/nonexistent/crm-tests/vite.hot';

    /**
     * Creates the application and runs the safety guards right away, before the parallel callbacks and the
     * traits (`RefreshDatabase` would run `migrate:fresh` on whatever database is configured). It also clears the
     * trusted host patterns that Symfony keeps in a static, so a test that ran as production cannot refuse the next test's host. It also points the security log at memory (BUG-87).
     */
    protected function refreshApplication(): void
    {
        SymfonyRequest::setTrustedHosts([]);

        parent::refreshApplication();

        $this->refuseRealMailOrQueue();
        $this->refuseNonTestingDatabase();
        $this->routeSecurityLogToMemory();
    }

    /**
     * Closes the stray sessions on the worker database before the traits (and so `RefreshDatabase`'s
     * `migrate:fresh`) run, so a process left over from an interrupted run cannot deadlock the schema drop (BUG-73).
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $this->closeStrayWorkerSessions();

        return parent::setUpTraits();
    }

    /**
     * Whether the sessions of other processes on the database must be closed before the schema reset: only for a
     * parallel worker database (`srw-crm-test_test_<n>`), and only while the reset is still to come. Never the base
     * testing database and never another database (BUG-73).
     */
    private static function shouldCloseStrayWorkerSessions(string $database, string|false|null $token, bool $migrated): bool
    {
        return ! $migrated
            && (bool) $token
            && preg_match('/^'.preg_quote(self::TESTING_DATABASE, '/').'_test_\d+\z/', $database) === 1;
    }

    /**
     * Terminates every other session on the current database, waiting up to 5 seconds for each one to exit so its
     * locks are gone before the schema drop. Returns how many sessions were targeted (BUG-73).
     */
    protected function terminateOtherSessionsOnCurrentDatabase(): int
    {
        return count(DB::select('select pg_terminate_backend(pid, 5000) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()'));
    }

    /**
     * Runs the session cleanup for the first test of a parallel worker that uses `RefreshDatabase` (BUG-73).
     */
    private function closeStrayWorkerSessions(): void
    {
        if (! isset(class_uses_recursive(static::class)[RefreshDatabase::class])) {
            return;
        }

        $shouldClose = self::shouldCloseStrayWorkerSessions(
            (string) config('database.connections.pgsql.database'),
            ParallelTesting::token(),
            RefreshDatabaseState::$migrated,
        );

        if ($shouldClose) {
            $this->terminateOtherSessionsOnCurrentDatabase();
        }
    }

    /**
     * Stops the test run when it could reach a real mailer or a real queue (a cached config, an exported
     * MAIL_MAILER / QUEUE_CONNECTION, or a Resend key that leaked in from the `.env` file).
     *
     * @throws RuntimeException
     */
    private function refuseRealMailOrQueue(): void
    {
        $unsafe = $this->app->configurationIsCached()
            || config('mail.default') !== 'array'
            || filled(config('services.resend.key'))
            || filled(config('resend.api_key'))
            || config('queue.default') !== 'sync'
            || config('queue.long_running_connection') !== 'sync';

        if ($unsafe) {
            throw new RuntimeException('Refusing to run the tests: they could reach a real mailer or queue. Run php artisan config:clear and check phpunit.xml.');
        }
    }

    /**
     * Stops the test run unless the default connection is pgsql on the testing database (or a parallel worker
     * copy of it), so `migrate:fresh` can never reach the dev database.
     *
     * @throws RuntimeException
     */
    private function refuseNonTestingDatabase(): void
    {
        $database = (string) config('database.connections.pgsql.database');

        $unsafe = config('database.default') !== 'pgsql'
            || preg_match('/^'.preg_quote(self::TESTING_DATABASE, '/').'(_test_\d+)?\z/', $database) !== 1;

        if ($unsafe) {
            throw new RuntimeException(sprintf(
                "Refusing to run the tests: the database '%s' is not the testing database '%s'. Run php artisan config:clear and check .env.testing and phpunit.xml.",
                config('database.default').'/'.$database,
                self::TESTING_DATABASE,
            ));
        }
    }

    /**
     * Points the security log at an in-memory handler so no test writes to the developer's storage/logs (BUG-87);
     * a test that needs a real daily file sets its own temp path.
     */
    private function routeSecurityLogToMemory(): void
    {
        config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);

        Log::forgetChannel('security');
    }

    /**
     * Disables Vite for the test and makes the fake report "dev server not running" whatever `public/hot` holds.
     * The framework fake ignores `useHotFile()`, so without this `Vite::isRunningHot()` reads the developer's
     * real `public/hot` while `composer run dev` runs and the dev origin leaks into the CSP header (BUG-98).
     */
    protected function withoutVite(): static
    {
        parent::withoutVite();

        $path = self::NO_VITE_HOT_FILE;

        (fn () => $this->hotFile = $path)->call($this->app->make(Vite::class));

        return $this;
    }
}
