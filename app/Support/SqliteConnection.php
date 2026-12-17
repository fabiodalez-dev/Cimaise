<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use PDOException;

/**
 * SQLite connection whose transactions take the write lock when they begin.
 *
 * PDO's own BEGIN is deferred: a transaction that reads before it writes is
 * refused at once, without the busy timeout, when another request wrote in
 * between. BEGIN IMMEDIATE waits for its turn instead. PDO does not know about
 * a transaction it did not open, so the state is tracked here.
 */
final class SqliteConnection extends PDO
{
    private bool $open = false;

    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) {
            throw new PDOException('There is already an active transaction');
        }
        $this->exec('BEGIN IMMEDIATE');
        return $this->open = true;
    }

    public function commit(): bool
    {
        if (!$this->open) {
            return parent::commit();
        }
        $this->exec('COMMIT');
        $this->open = false;
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->open) {
            return parent::rollBack();
        }
        // Some errors make SQLite roll back by itself, and then this throws:
        // the transaction is over either way.
        $this->open = false;
        $this->exec('ROLLBACK');
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->open || parent::inTransaction();
    }
}
