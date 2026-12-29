<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-3 P-01: says whether the live database connection runs with the settings concurrent writers need. Production is one
 * SQLite file written by web requests, the cron-driven queue worker and the scheduler at the same time; without WAL, a
 * busy timeout and IMMEDIATE transactions, checkout, the payment webhook and seller edits fail with "database is locked".
 *
 * Read-only: it runs PRAGMA queries and changes nothing. It prints no file path (deploy logs of a public repository are
 * public). In production a missing setting is a failure (exit 1); elsewhere a warning. deploy.yml runs it after every
 * release and turns a failure into a warning, so a tuning problem is reported without keeping the site down.
 */
class DatabaseCheck extends Command
{
    protected $signature = 'emall:db-check';

    protected $description = 'Check that the database connection runs with the settings concurrent writers need (SQLite: WAL, busy timeout, IMMEDIATE)';

    public function handle(): int
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $this->mariadb();
        }

        if ($driver !== 'sqlite') {
            $this->line("driver: {$driver} (the SQLite settings do not apply)");

            return self::SUCCESS;
        }

        try {
            $pdo = $connection->getPdo();
        } catch (\Throwable $e) {
            // The exception names the file path; say what failed without it.
            $this->error('FAIL: the SQLite database could not be opened ('.class_basename($e).'). Check DB_DATABASE in .env.');

            return self::FAILURE;
        }

        $journal = strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
        $timeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $synchronous = ['0' => 'off', '1' => 'normal', '2' => 'full', '3' => 'extra'][(string) $pdo->query('PRAGMA synchronous')->fetchColumn()] ?? 'unknown';
        $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1 ? 'on' : 'off';
        $mode = strtoupper((string) ($connection->getConfig('transaction_mode') ?? 'DEFERRED'));
        $memory = $journal === 'memory';

        $this->line("driver: sqlite, journal_mode: {$journal}, busy_timeout: {$timeout} ms, synchronous: {$synchronous}, transaction_mode: {$mode}, foreign_keys: {$foreignKeys}, php: ".PHP_VERSION);

        $problems = [];

        if (! $memory && $journal !== 'wal') {
            $problems[] = "journal_mode is {$journal}, not wal";
        }

        if ($timeout < 1000) {
            $problems[] = "busy_timeout is {$timeout} ms (at least 1000)";
        }

        if ($mode !== 'IMMEDIATE') {
            $problems[] = "transaction_mode is {$mode}, not IMMEDIATE";
        } elseif (PHP_VERSION_ID < 80400) {
            // Laravel only issues BEGIN IMMEDIATE on PHP 8.4 and later; older PHP silently starts DEFERRED transactions.
            $problems[] = 'PHP '.PHP_VERSION.' ignores transaction_mode (Laravel needs PHP 8.4 for BEGIN IMMEDIATE)';
        }

        if ($problems === []) {
            $this->info('ok: concurrent writers wait their turn instead of failing'.($memory ? ' (in-memory database: no journal file)' : ''));

            return self::SUCCESS;
        }

        $message = implode('; ', $problems).'. Concurrent checkouts, payment webhooks and seller edits can fail with "database is locked" (config/database.php, DB_* in .env).';

        if (app()->environment('production')) {
            $this->error('FAIL: '.$message);

            return self::FAILURE;
        }

        $this->warn('WARN: '.$message);

        return self::SUCCESS;
    }

    /** The settings config/database.php asks for, as the server really applies them to this connection. */
    private function mariadb(): int
    {
        $now = DB::selectOne('select version() as version, @@session.sql_mode as mode, @@session.time_zone as zone, @@session.character_set_connection as letters, @@session.default_storage_engine as engine');
        $isolation = str_replace('-', ' ', (string) (DB::selectOne("show session variables where Variable_name in ('tx_isolation', 'transaction_isolation')")->Value ?? ''));
        $this->line("driver: mariadb, server: {$now->version}, isolation: {$isolation}, time zone: {$now->zone}, letters: {$now->letters}, engine: {$now->engine}");

        $problems = array_keys(array_filter([
            'too long or wrong values are not refused (strict mode is off)' => ! str_contains($now->mode, 'STRICT_TRANS_TABLES'),
            'a change does not see what the one before it saved (READ COMMITTED is off)' => $isolation !== 'READ COMMITTED',
            'times are not kept in UTC' => $now->zone !== '+00:00',
            'not every letter can be stored (utf8mb4 is off)' => $now->letters !== 'utf8mb4',
            'new tables cannot be locked by row (InnoDB is not the default)' => $now->engine !== 'InnoDB',
        ]));

        if ($problems === []) {
            $this->info('ok: changes wait their turn, and wrong values are refused');

            return self::SUCCESS;
        }

        $this->error('FAIL: '.implode('; ', $problems).' (config/database.php).');

        return app()->environment('production') ? self::FAILURE : self::SUCCESS;
    }
}
