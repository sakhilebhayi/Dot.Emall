<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EA-3 P-01: production is one SQLite file written by web requests, the cron-driven queue worker and the scheduler at
 * once. lockForUpdate() is a no-op on SQLite, so checkout (read stock, then write), the payment webhook (read the
 * payment, then apply) and the seller's stock edit rely on the transaction mode:
 *
 *  - DEFERRED (the old setting): a transaction whose snapshot went stale (someone else wrote between its read and its
 *    write) is refused at once with "database is locked", whatever the busy timeout;
 *  - IMMEDIATE (shipped): the transaction holds the write lock from its first statement, so nobody can write in between;
 *    the other writer waits (busy_timeout) instead.
 *
 * A second PDO connection to the same temporary file plays "someone else". The application's own connection is never
 * touched, so this runs the same on the SQLite and the PostgreSQL suites.
 */
class SqliteSettingsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not installed.');
        }

        $this->file = (string) tempnam(sys_get_temp_dir(), 'emall-sqlite-');
        $pdo = new \PDO('sqlite:'.$this->file);
        $pdo->exec('CREATE TABLE stock (id INTEGER PRIMARY KEY, units INTEGER NOT NULL)');
        $pdo->exec('INSERT INTO stock (units) VALUES (1)');
    }

    protected function tearDown(): void
    {
        DB::purge('probe');

        foreach ([$this->file, $this->file.'-wal', $this->file.'-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function probe(array $overrides = []): Connection
    {
        DB::purge('probe');
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), ['database' => $this->file], $overrides)]);

        return DB::connection('probe');
    }

    /** Someone else's connection, which gives up at once instead of waiting. */
    private function other(): \PDO
    {
        $pdo = new \PDO('sqlite:'.$this->file, null, null, [\PDO::ATTR_TIMEOUT => 0]);
        $pdo->exec('PRAGMA busy_timeout = 0');

        return $pdo;
    }

    public function test_the_shipped_settings_are_applied_to_a_fresh_file_connection(): void
    {
        $pdo = $this->probe()->getPdo();

        $this->assertSame('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('PRAGMA synchronous')->fetchColumn(), 'synchronous NORMAL');
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame('IMMEDIATE', strtoupper((string) config('database.connections.sqlite.transaction_mode')));
    }

    public function test_an_in_memory_database_accepts_the_same_settings(): void
    {
        // The test suite runs on :memory:, where WAL does not apply: SQLite answers "memory" instead of failing.
        $pdo = $this->probe(['database' => ':memory:'])->getPdo();

        $this->assertSame('memory', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function test_under_deferred_a_write_on_a_stale_read_is_refused_at_once(): void
    {
        $db = $this->probe(['transaction_mode' => 'DEFERRED']);
        $other = $this->other();

        try {
            $db->transaction(function () use ($db, $other) {
                $units = (int) $db->table('stock')->value('units');
                $other->exec('UPDATE stock SET units = 0');
                $db->table('stock')->update(['units' => $units - 1]);
            });
            $this->fail('The write on a stale read should have been refused.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function test_under_immediate_nobody_can_write_between_the_read_and_the_write(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Laravel issues BEGIN IMMEDIATE only on PHP 8.4 and later.');
        }

        $db = $this->probe();
        $other = $this->other();
        $refused = false;

        $db->transaction(function () use ($db, $other, &$refused) {
            $units = (int) $db->table('stock')->value('units');

            try {
                $other->exec('UPDATE stock SET units = 0');
            } catch (\PDOException $e) {
                $refused = str_contains($e->getMessage(), 'locked');
            }

            $db->table('stock')->update(['units' => $units - 1]);
        });

        $this->assertTrue($refused, 'the other writer must be held off (in real use it waits for the busy timeout)');
        $this->assertSame(0, (int) $db->table('stock')->value('units'));

        $other->exec('UPDATE stock SET units = 5');
        $this->assertSame(5, (int) $db->table('stock')->value('units'));
    }

    public function test_the_check_passes_with_the_shipped_settings(): void
    {
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), ['database' => $this->file])]);
        config(['database.default' => 'probe']);

        $code = Artisan::call('emall:db-check');
        $out = Artisan::output();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('journal_mode: wal', $out);
        $this->assertStringContainsString('busy_timeout: 5000 ms', $out);
        $this->assertStringContainsString('transaction_mode: IMMEDIATE', $out);
        $this->assertStringContainsString('ok:', $out);
        $this->assertStringNotContainsString($this->file, $out, 'the check never prints the database path');
    }

    public function test_the_old_settings_warn_outside_production_and_fail_in_production(): void
    {
        $old = ['database' => $this->file, 'busy_timeout' => null, 'journal_mode' => null, 'synchronous' => null, 'transaction_mode' => 'DEFERRED'];
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), $old)]);
        config(['database.default' => 'probe']);

        $code = Artisan::call('emall:db-check');
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('WARN', $out);
        $this->assertStringContainsString('not wal', $out);
        $this->assertStringContainsString('not IMMEDIATE', $out);

        $this->app['env'] = 'production';
        DB::purge('probe');
        $code = Artisan::call('emall:db-check');
        $out = Artisan::output();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('FAIL', $out);
    }

    public function test_a_missing_database_file_fails_without_printing_its_path(): void
    {
        $missing = $this->file.'-missing';
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), ['database' => $missing])]);
        config(['database.default' => 'probe']);

        $code = Artisan::call('emall:db-check');
        $out = Artisan::output();

        $this->assertSame(1, $code, $out);
        $this->assertStringNotContainsString($missing, $out);
    }
}
