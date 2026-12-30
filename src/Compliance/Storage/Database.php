<?php

namespace JBadarneh\JoFotara\Compliance\Storage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use PDO;
use Throwable;

/**
 * Thin layer over PDO: transactions, time and driver differences
 */
final class Database
{
    public readonly string $driver;

    private int $depth = 0;

    private bool $ownsTransaction = false;

    /**
     * @param  Closure(): DateTimeImmutable|null  $clock
     */
    public function __construct(public readonly PDO $pdo, private readonly ?Closure $clock = null)
    {
        $this->driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (! in_array($this->driver, ['sqlite', 'mysql'], true)) {
            throw new ComplianceException('database_unsupported', "Database driver '{$this->driver}' is not supported; use MySQL/MariaDB or SQLite");
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($this->driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 10000');
        }
    }

    /**
     * Run a callback atomically. Nested calls join the outer transaction, and so
     * does a transaction the host application already opened on this connection.
     * On MySQL such a host transaction must use READ COMMITTED.
     */
    public function transaction(Closure $callback): mixed
    {
        if ($this->depth === 0) {
            $this->ownsTransaction = ! $this->pdo->inTransaction();
            if ($this->ownsTransaction) {
                // After waiting for a lock we must see what the other transaction
                // wrote. MySQL's default isolation would show an older state, and
                // SQLite needs the write lock up front.
                if ($this->driver === 'mysql') {
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                }
                $this->pdo->exec($this->driver === 'sqlite' ? 'BEGIN IMMEDIATE' : 'START TRANSACTION');
            }
        }

        $this->depth++;
        try {
            $result = $callback();
            $this->depth--;
            if ($this->depth === 0 && $this->ownsTransaction) {
                $this->pdo->exec('COMMIT');
            }

            return $result;
        } catch (Throwable $e) {
            $this->depth--;
            if ($this->depth === 0 && $this->ownsTransaction) {
                $this->pdo->exec('ROLLBACK');
            }

            throw $e;
        }
    }

    public function execute(string $sql, array $parameters = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    public function insert(string $table, array $values): int
    {
        $columns = array_keys($values);
        $this->execute(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?'))),
            array_values($values)
        );

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $parameters = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $parameters = []): ?array
    {
        return $this->all($sql, $parameters)[0] ?? null;
    }

    /**
     * Suffix that locks the selected rows until the transaction ends
     */
    public function forUpdate(): string
    {
        return $this->driver === 'mysql' ? ' FOR UPDATE' : '';
    }

    /**
     * Take the next value of a named, gapless sequence. Must run in a transaction.
     */
    public function nextInSequence(string $name): int
    {
        $row = $this->one('SELECT value FROM jofotara_sequences WHERE name = ?'.$this->forUpdate(), [$name]);
        $value = (int) $row['value'] + 1;
        $this->execute('UPDATE jofotara_sequences SET value = ? WHERE name = ?', [$value, $name]);

        return $value;
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock ? ($this->clock)() : new DateTimeImmutable('now');
    }

    /**
     * Current time as stored in every table: UTC, sortable as text
     */
    public function timestamp(int $offsetSeconds = 0): string
    {
        return $this->now()->modify("$offsetSeconds seconds")->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Today's date in Jordan
     */
    public function today(): string
    {
        return $this->now()->setTimezone(new DateTimeZone('Asia/Amman'))->format('Y-m-d');
    }
}
