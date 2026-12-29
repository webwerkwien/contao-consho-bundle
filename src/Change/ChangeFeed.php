<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

/**
 * "What has changed since number n?" — without ever missing something.
 *
 * The id of an entry will not do as that number. It is given out on INSERT,
 * the row shows on COMMIT: purchase A takes 11, purchase B takes 12 and is
 * done first, somebody reads up to 12 and never asks for 11 again. So the
 * number is given out here, afterwards, to entries that are committed. One
 * still under way stays invisible and gets a higher number later.
 */
class ChangeFeed
{
    private const COUNTER = 'change_number';
    private const BATCH = 1000;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Each changed object once, by its latest entry, in the order of the numbers.
     *
     * @param list<ChangedObject> $objects
     * @param string              $except  an origin whose own changes are left out — but only where
     *                                     nobody else has changed the object since
     *
     * @throws UnknownChangeNumber
     */
    public function since(int $number, array $objects, int $limit, string $except = ''): ChangePage
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The limit is at least 1.');
        }

        // Read before the changes: what is numbered in between belongs to the next page.
        $upTo = $this->current();

        if ($number > $upTo) {
            throw new UnknownChangeNumber(\sprintf('The change log has not reached number %d.', $number));
        }

        // An object stands at its latest entry by somebody ELSE and is told as
        // it is now. Told at its very latest, one's own, it could stand behind
        // the end of a page that already covers the other's change — and the
        // next page, asked from there, would find only one's own.
        $other = '' === $except ? '' : ' AND %s.origin <> ?';
        $sql = 'SELECT c.object, c.objectId, n.action, c.number, n.tstamp
                  FROM tl_consho_change c
                  JOIN tl_consho_change n ON n.object = c.object AND n.objectId = c.objectId AND n.number = (
                       SELECT MAX(m.number) FROM tl_consho_change m
                        WHERE m.object = c.object AND m.objectId = c.objectId
                   )
                 WHERE c.number > ? AND c.number <= ? AND c.object IN (?)'.\sprintf($other, 'c').'
                   AND NOT EXISTS (
                       SELECT 1 FROM tl_consho_change l
                        WHERE l.object = c.object AND l.objectId = c.objectId AND l.number > c.number AND l.number <= ?'.\sprintf($other, 'l').'
                   )';
        $own = '' === $except ? [] : [$except];
        $names = array_map(static fn (ChangedObject $object): string => $object->value, $objects);
        $params = [$number, $upTo, $names, ...$own, $upTo, ...$own];
        $types = [
            ParameterType::INTEGER, ParameterType::INTEGER, ArrayParameterType::STRING,
            ...array_map(static fn (): ParameterType => ParameterType::STRING, $own),
            ParameterType::INTEGER,
            ...array_map(static fn (): ParameterType => ParameterType::STRING, $own),
        ];

        // One more than asked for says whether there is another page.
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY c.number LIMIT '.($limit + 1), $params, $types);
        $more = \count($rows) > $limit;

        $changes = array_map(
            static fn (array $row): Change => new Change(
                ChangedObject::from((string) $row['object']),
                (int) $row['objectId'],
                ChangeAction::from((string) $row['action']),
                (int) $row['number'],
                (int) $row['tstamp'],
            ),
            \array_slice($rows, 0, $limit),
        );

        return new ChangePage($changes, $more ? $changes[$limit - 1]->number : $upTo, $more);
    }

    /**
     * The latest number, for a first full comparison: fetch this, read
     * everything, then ask since() with it.
     */
    public function current(): int
    {
        $this->assignNumbers();

        // Compacting keeps the highest number of every object, so the highest of all stays.
        return (int) $this->connection->fetchOne('SELECT MAX(number) FROM tl_consho_change');
    }

    /**
     * @return int how many entries got their number
     */
    public function assignNumbers(): int
    {
        // Inside a transaction this would read what was committed when that
        // began, and hold the counter until it ends.
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('The change log is not numbered inside a transaction.');
        }

        // Most calls find nothing to do and need no lock.
        if (false === $this->connection->fetchOne('SELECT 1 FROM tl_consho_change WHERE number IS NULL LIMIT 1')) {
            return 0;
        }

        $this->createCounter();
        $total = 0;

        do {
            $numbered = $this->connection->transactional(fn (): int => $this->assignBatch());
            $total += $numbered;
        } while (self::BATCH === $numbered);

        return $total;
    }

    /**
     * Keeps, per object AND origin, the entry with the highest number. The
     * table grows with the objects, not with time, and an old number stays
     * good forever. Per origin, or since() could not tell any more that
     * somebody else changed the object before one's own change.
     *
     * @return int how many entries went
     */
    public function compact(): int
    {
        $upTo = $this->current();
        $after = 0;
        $total = 0;

        do {
            $ids = array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT c.id FROM tl_consho_change c
                  WHERE c.id > ? AND c.number <= ?
                    AND EXISTS (
                        SELECT 1 FROM tl_consho_change l
                         WHERE l.object = c.object AND l.objectId = c.objectId AND l.origin = c.origin AND l.number > c.number
                    )
                  ORDER BY c.id LIMIT '.self::BATCH,
                [$after, $upTo],
                [ParameterType::INTEGER, ParameterType::INTEGER],
            ));

            if ([] !== $ids) {
                $after = $ids[\count($ids) - 1];
                $total += (int) $this->connection->executeStatement('DELETE FROM tl_consho_change WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
            }
        } while (self::BATCH === \count($ids));

        return $total;
    }

    /**
     * The counter row is the lock. An UPDATE takes it on every database,
     * SELECT … FOR UPDATE is unknown to SQLite.
     *
     * The entries are read AFTER it and without a lock, then updated by id:
     * "UPDATE … WHERE number IS NULL" would wait for every purchase under way
     * and make new ones wait.
     */
    private function assignBatch(): int
    {
        $this->connection->executeStatement('UPDATE tl_consho_projection_state SET tstamp = ? WHERE name = ?', [time(), self::COUNTER]);
        // The highest number as well: a marker that got lost starts at 0, the log does not.
        $counter = max(
            (int) $this->connection->fetchOne('SELECT value FROM tl_consho_projection_state WHERE name = ?', [self::COUNTER]),
            (int) $this->connection->fetchOne('SELECT MAX(number) FROM tl_consho_change'),
        );

        $ids = array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_change WHERE number IS NULL ORDER BY id LIMIT '.self::BATCH));

        if ([] === $ids) {
            return 0;
        }

        // One statement for the batch: the ids moved behind the counter. That
        // leaves gaps where the ids have some, which nobody minds.
        $shift = $counter + 1 - $ids[0];
        $this->connection->executeStatement(
            'UPDATE tl_consho_change SET number = id + (?) WHERE id IN (?)',
            [$shift, $ids],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER],
        );
        $this->connection->executeStatement(
            'UPDATE tl_consho_projection_state SET value = ? WHERE name = ?',
            [$ids[\count($ids) - 1] + $shift, self::COUNTER],
        );

        return \count($ids);
    }

    private function createCounter(): void
    {
        if (false !== $this->connection->fetchOne('SELECT 1 FROM tl_consho_projection_state WHERE name = ?', [self::COUNTER])) {
            return;
        }

        try {
            $this->connection->insert('tl_consho_projection_state', ['tstamp' => time(), 'name' => self::COUNTER, 'value' => 0]);
        } catch (UniqueConstraintViolationException) {
            // Somebody else was first.
        }
    }
}
