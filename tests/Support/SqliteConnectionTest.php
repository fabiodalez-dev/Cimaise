<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Database;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SqliteConnectionTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/cimaise_conn_' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->open()->pdo()->exec('CREATE TABLE t (v TEXT UNIQUE)');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->path . $suffix);
        }
    }

    private function open(): Database
    {
        return new Database(database: $this->path, isSqlite: true);
    }

    public function testATransactionThatReadsFirstCannotBeOvertakenByAnotherWriter(): void
    {
        $a = $this->open()->pdo();
        $b = $this->open()->pdo();
        $b->exec('PRAGMA busy_timeout = 50');

        $a->beginTransaction();
        self::assertSame(0, (int) $a->query('SELECT COUNT(*) FROM t')->fetchColumn());
        try {
            $b->exec("INSERT INTO t VALUES ('b')");
            self::fail('the other connection should have to wait');
        } catch (PDOException $e) {
            self::assertSame(5, $e->errorInfo[1]);
        }
        $a->exec("INSERT INTO t VALUES ('a')");
        self::assertTrue($a->inTransaction());
        $a->commit();
        self::assertFalse($a->inTransaction());

        $b->exec("INSERT INTO t VALUES ('b')");
        self::assertSame(2, (int) $a->query('SELECT COUNT(*) FROM t')->fetchColumn());
    }

    public function testOptionalWorkGivesUpOnALockSoonerThanTheRest(): void
    {
        $writer = $this->open()->pdo();
        $pdo = $this->open()->pdo();
        $writer->beginTransaction();
        $start = microtime(true);
        try {
            Database::withLockTimeout($pdo, 100, fn () => $pdo->beginTransaction());
            self::fail('the lock is taken');
        } catch (PDOException $e) {
            self::assertSame(5, $e->errorInfo[1]);
        }
        self::assertLessThan(5, microtime(true) - $start);
        self::assertSame(30000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $writer->rollBack();
    }

    public function testRollBackUndoesTheWritesAndNestingIsRefused(): void
    {
        $pdo = $this->open()->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO t VALUES ('x')");
        try {
            $pdo->beginTransaction();
            self::fail('a nested transaction should be refused');
        } catch (PDOException) {
            self::assertTrue($pdo->inTransaction());
        }
        $pdo->rollBack();
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn());
    }
}
