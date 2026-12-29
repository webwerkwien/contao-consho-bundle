<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Doctrine\DBAL\Connection;

/**
 * Writes orders, products and stocks, and the change log with them.
 *
 * The methods answer as those of Doctrine's Connection do. Beyond that:
 *
 *  - The write and its entry are one transaction. Inside a caller's
 *    transaction they simply join it, WITHOUT a savepoint: after a deadlock
 *    the database has rolled everything back, the savepoint included, and
 *    rolling back to it would replace the exception callers retry on.
 *  - No row hit, no entry.
 *  - `tstamp` stays the caller's. Several places read it as a clock or a mark.
 *  - The id of a new row comes from lastInsertId() HERE. The connection's own
 *    is the log's by then.
 */
class TrackedWrites
{
    private int $lastInsertId = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly ChangeOwner $owner,
        private readonly ChangeLog $log,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $types by column name
     */
    public function insert(string $table, array $data, array $types = []): int
    {
        $object = $this->owner->object($table);

        return $this->together(function () use ($object, $table, $data, $types): int {
            $rows = (int) $this->connection->insert($table, $data, $this->types($types));
            $this->lastInsertId = (int) ($data['id'] ?? $this->connection->lastInsertId());

            if ($rows > 0) {
                // What the row says about its owner, or its id where it says nothing.
                $this->log->record($object, $this->owner->owners($table, ['id' => $this->lastInsertId, ...$this->only($table, $data)]));
            }

            return $rows;
        });
    }

    /** The id of the row insert() wrote last. */
    public function lastInsertId(): int
    {
        return $this->lastInsertId;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $types    by column name
     */
    public function update(string $table, array $data, array $criteria, array $types = []): int
    {
        $object = $this->owner->object($table);

        return $this->together(function () use ($object, $table, $data, $criteria, $types): int {
            $types = $this->types($types);
            $moves = [] !== array_filter(array_keys($data), fn (string $column): bool => $this->owner->decides($table, $column));

            // Read before only where the criteria no longer find the rows
            // afterwards, or where the row leaves its owner.
            $before = $moves || [] !== array_intersect_key($criteria, $data);
            $owners = $before ? $this->owner->owners($table, $criteria, $types) : [];
            $rows = (int) $this->connection->update($table, $data, $criteria, $types);

            if ($rows > 0) {
                if (!$before || $moves) {
                    $owners = [...$owners, ...$this->owner->owners($table, [...$criteria, ...array_intersect_key($data, $criteria), ...($moves ? $this->only($table, $data) : [])], $types)];
                }

                $this->log->record($object, $owners);
            }

            return $rows;
        });
    }

    /**
     * Child rows first, the object last: the latest entry is the one that
     * counts, and a child deleted afterwards would report the object as
     * changed instead of gone.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $types    by column name
     */
    public function delete(string $table, array $criteria, array $types = []): int
    {
        $object = $this->owner->object($table);

        return $this->together(function () use ($object, $table, $criteria, $types): int {
            $types = $this->types($types);
            $owners = $this->owner->owners($table, $criteria, $types);
            $rows = (int) $this->connection->delete($table, $criteria, $types);

            if ($rows > 0) {
                $gone = $this->owner->gone($table, $owners);
                $this->log->record($object, $gone, ChangeAction::Delete);
                $this->log->record($object, array_values(array_diff($owners, $gone)));
            }

            return $rows;
        });
    }

    /**
     * A conditional or joined statement, unchanged. SQL is not taken apart
     * here, so the caller names the rows it is about — the ROWS of the table,
     * not their object: a stock is known by its article, and nobody would
     * notice the two ids mixed up.
     *
     * @param int|list<int>            $ids
     * @param array<int|string, mixed> $params
     * @param array<int|string, mixed> $types
     * @param bool                     $deletes whether the statement deletes the rows
     */
    public function statement(string $table, array|int $ids, string $sql, array $params = [], array $types = [], bool $deletes = false): int
    {
        $object = $this->owner->object($table);

        // The statement would run and nobody would hear of it.
        if ([] === $ids) {
            throw new \InvalidArgumentException('Name the rows the statement is about.');
        }

        return $this->together(function () use ($object, $table, $ids, $sql, $params, $types, $deletes): int {
            $owners = $deletes ? $this->ownersOf($table, (array) $ids) : [];
            $rows = (int) $this->connection->executeStatement($sql, $params, $types);

            if ($rows > 0) {
                $owners = $deletes ? $owners : $this->ownersOf($table, (array) $ids);
                $gone = $deletes ? $this->owner->gone($table, $owners) : [];
                $this->log->record($object, $gone, ChangeAction::Delete);
                $this->log->record($object, array_values(array_diff($owners, $gone)));
            }

            return $rows;
        });
    }

    /**
     * @param array<int> $ids
     *
     * @return list<int>
     */
    private function ownersOf(string $table, array $ids): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (int $id): array => $this->owner->owners($table, ['id' => $id]), array_values($ids)))));
    }

    /**
     * @param \Closure(): int $work
     */
    private function together(\Closure $work): int
    {
        return $this->connection->isTransactionActive() ? $work() : $this->connection->transactional($work);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function only(string $table, array $data): array
    {
        return array_filter($data, fn (string $column): bool => $this->owner->decides($table, $column), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Doctrine also takes types by position, across data and criteria. Here
     * they are needed a second time, for the criteria alone.
     *
     * @param array<int|string, mixed> $types
     *
     * @return array<string, \Doctrine\DBAL\ParameterType|string>
     */
    private function types(array $types): array
    {
        if ([] !== $types && array_is_list($types)) {
            throw new \InvalidArgumentException('Name the types by column.');
        }

        /** @var array<string, \Doctrine\DBAL\ParameterType|string> $types */
        return $types;
    }
}
