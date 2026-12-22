<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Database\AbstractRepository;
use Closure;
use RuntimeException;
use Throwable;

/** A repository whose writes feed the parser's snapshot: every write that changes a row bumps the directory version. */
abstract class DirectoryRepository extends AbstractRepository
{
    private bool $inTransaction = false;
    private bool $changedInTransaction = false;

    public function __construct(DatabaseConnection $database, private ?DirectoryVersion $version = null)
    {
        parent::__construct($database);
    }

    /** @param array<string, scalar|null> $values */
    public function insert(array $values): int
    {
        $id = parent::insert($values);
        $this->changed(1);

        return $id;
    }

    /** @param array<string, scalar|null> $values */
    public function update(int $id, array $values): int
    {
        return $this->changed(parent::update($id, $values));
    }

    public function delete(int $id): int
    {
        return $this->changed(parent::delete($id));
    }

    /** Inside a transaction the bump waits for the commit, so a rolled-back write never invalidates the cache. */
    protected function changed(int $rows): int
    {
        if ($rows > 0 && $this->inTransaction) {
            $this->changedInTransaction = true;
        } elseif ($rows > 0) {
            $this->version?->bump();
        }

        return $rows;
    }

    /** Runs one write statement; false from the database is an exception, never a silent no-op. */
    protected function write(string $query, string $operation): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($query);
        if ($result === false) {
            throw new RuntimeException('The database could not ' . $operation . ': ' . $this->database->lastError());
        }

        return $result;
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    protected function transaction(Closure $work, bool $alwaysBump = false): mixed
    {
        $this->write('START TRANSACTION', 'start a directory update');
        [$this->inTransaction, $this->changedInTransaction] = [true, false];
        try {
            $result = $work();
            $this->write('COMMIT', 'commit the directory update');
        } catch (Throwable $failure) {
            $this->database->clearLastError();
            $this->database->query('ROLLBACK');
            throw $failure;
        } finally {
            $this->inTransaction = false;
        }
        if ($alwaysBump || $this->changedInTransaction) {
            $this->version?->bump();
        }

        return $result;
    }
}
